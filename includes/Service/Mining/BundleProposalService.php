<?php
/**
 * Bundle proposal pipeline (WooCommerce).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Mining;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Repository\BundleProposalRepository;
use MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository;

/**
 * The merchant-reviewable workflow that turns a mined bundle opportunity
 * into an enabled bundle only after a merchant approves it, recording every
 * state transition for audit. This service owns:
 *
 *   1. the STATE MACHINE (pending -> approved -> draft -> enabled, with
 *      rejected as a terminal branch) + its allow-list of legal moves;
 *   2. AUDIT LOGGING: every transition writes a bundle-proposal-audit row in
 *      the SAME operation as the status change, so a proposal always carries
 *      who/when/from->to/note;
 *   3. CREATE-FROM-OPPORTUNITY: the OpportunityPromoter calls
 *      create_pending_proposal() for each promoted bundle opportunity,
 *      copying the scoring lifts the opportunity already persisted;
 *   4. APPROVE / REJECT / ENABLE: the admin page drives a proposal through
 *      the machine. Approve walks pending -> approved -> draft -> enabled,
 *      flipping the source opportunity to the bundle action (the WooCommerce
 *      analog of the live BC cart-discount promotion) best-effort along the
 *      way.
 *
 * Idempotent + best-effort: re-approving an already-enabled proposal is a
 * no-op; create_pending_proposal() will not create a duplicate pending
 * proposal for the same opportunity; an illegal transition returns ok=false
 * (never throws) so the route can branch a banner without a try/catch.
 *
 * WooCommerce port of
 * packages/bigcommerce/app/services/promotions/bundleProposal.server.ts.
 * The BC tenant scoping (storeHash) is dropped for the single-store install,
 * and the BC live cart-discount creation (createPromotionForOpportunity) is
 * replaced by the WooCommerce bundle-action flip, which the storefront FBT /
 * bundle surfaces already read.
 */
final class BundleProposalService {

	public const STATUS_PENDING  = 'pending';
	public const STATUS_APPROVED = 'approved';
	public const STATUS_DRAFT    = 'draft';
	public const STATUS_ENABLED  = 'enabled';
	public const STATUS_REJECTED = 'rejected';

	public const DISCOUNT_PERCENT = 'percent';
	public const DISCOUNT_FIXED   = 'fixed';

	/** Pipeline order the admin page groups + renders sections in. */
	public const STATUS_ORDER = array(
		self::STATUS_PENDING,
		self::STATUS_APPROVED,
		self::STATUS_DRAFT,
		self::STATUS_ENABLED,
		self::STATUS_REJECTED,
	);

	/**
	 * Legal transitions. The merchant-driven happy path is
	 * pending -> approved -> enabled; "draft" is the state a proposal sits in
	 * once the bundle action has been wired but is not yet enabled. Approve
	 * flows through draft internally on its way to enabled, and a draft can be
	 * re-enabled. Reject is reachable from any non-terminal state. An enabled
	 * proposal can be un-enabled back to draft (which tears its bundle discount
	 * coupon down); rejected is terminal (no outgoing edges).
	 *
	 * @var array<string, list<string>>
	 */
	private const LEGAL_TRANSITIONS = array(
		self::STATUS_PENDING  => array( self::STATUS_APPROVED, self::STATUS_REJECTED ),
		self::STATUS_APPROVED => array( self::STATUS_DRAFT, self::STATUS_ENABLED, self::STATUS_REJECTED ),
		self::STATUS_DRAFT    => array( self::STATUS_ENABLED, self::STATUS_REJECTED ),
		self::STATUS_ENABLED  => array( self::STATUS_DRAFT ),
		self::STATUS_REJECTED => array(),
	);

	public function __construct(
		private readonly BundleProposalRepository $proposals,
		private readonly OpportunityRepository $opportunities
	) {}

	/**
	 * Normalise a stored / submitted status onto the enum, defaulting safe to
	 * pending so a bad value can never widen the state machine.
	 */
	public static function resolve_status( ?string $raw ): string {
		$raw = (string) $raw;
		return in_array( $raw, self::STATUS_ORDER, true ) ? $raw : self::STATUS_PENDING;
	}

	/** Coerce a submitted discount type to one of the two valid values. */
	public static function resolve_discount_type( ?string $raw ): string {
		return (string) $raw === self::DISCOUNT_FIXED ? self::DISCOUNT_FIXED : self::DISCOUNT_PERCENT;
	}

	/**
	 * Pure predicate: is moving $from -> $to a legal state-machine edge? A
	 * no-op move ($from === $to) is NOT legal: callers short-circuit equal
	 * states, and an X -> X audit row would be confusing.
	 */
	public static function can_transition( string $from, string $to ): bool {
		if ( $from === $to ) {
			return false;
		}
		$allowed = self::LEGAL_TRANSITIONS[ $from ] ?? array();
		return in_array( $to, $allowed, true );
	}

	/**
	 * Apply a single state transition + write the audit row in one logical
	 * operation. Returns ok=false (never throws) when the proposal is missing
	 * or the move is illegal, so callers can branch a banner.
	 *
	 * $actor is the WP user id (stringified) for a merchant action, or
	 * 'system' for a pipeline-driven move. $note is free-form + non-PII.
	 *
	 * @return array{ok:bool, from:string, to:string, error?:string}
	 */
	public function transition( int $proposal_id, string $to, string $actor, ?string $note = null ): array {
		$current = $this->proposals->find( $proposal_id );
		if ( $current === null ) {
			return array(
				'ok'    => false,
				'from'  => self::STATUS_PENDING,
				'to'    => $to,
				'error' => 'not_found',
			);
		}
		$from = self::resolve_status( (string) $current['status'] );
		if ( ! self::can_transition( $from, $to ) ) {
			return array(
				'ok'    => false,
				'from'  => $from,
				'to'    => $to,
				'error' => 'illegal_transition',
			);
		}

		// Status change + audit row in the same operation: the audit always
		// records a transition that actually landed.
		$this->proposals->update_status( $proposal_id, $to );
		$this->proposals->insert_audit( $proposal_id, $from, $to, $actor, $note );

		return array(
			'ok'   => true,
			'from' => $from,
			'to'   => $to,
		);
	}

	/**
	 * Create a pending proposal for a promoted bundle opportunity + its
	 * initial "created" audit row. Idempotent per opportunity: if a proposal
	 * already exists for the opportunity we return it unchanged so a re-run of
	 * the promoter does not duplicate proposals or reset one a merchant
	 * already acted on. Best-effort: returns null on any failure so the
	 * mining run never breaks.
	 *
	 * @param int[]      $product_ids
	 * @return array{id:int, created:bool}|null
	 */
	public function create_pending_proposal(
		int $opportunity_id,
		array $product_ids,
		string $proposed_name,
		string $discount_type,
		float $discount_value,
		?float $est_profit_lift,
		?float $est_revenue_lift,
		?string $proposed_sku = null,
		?string $proposed_description = null
	): ?array {
		try {
			if ( $opportunity_id > 0 ) {
				$existing = $this->proposals->find_by_opportunity( $opportunity_id );
				if ( $existing !== null ) {
					return array(
						'id'      => (int) $existing['id'],
						'created' => false,
					);
				}
			}

			$ids = array_values( array_unique( array_map( 'intval', $product_ids ) ) );
			$ids = array_values( array_filter( $ids, static fn ( int $v ): bool => $v > 0 ) );

			$id = $this->proposals->insert(
				array(
					'opportunity_id'       => $opportunity_id > 0 ? $opportunity_id : null,
					'product_ids'          => (string) wp_json_encode( $ids ),
					'proposed_name'        => $proposed_name,
					'proposed_description' => $proposed_description,
					'proposed_sku'         => $proposed_sku,
					'discount_type'        => self::resolve_discount_type( $discount_type ),
					'discount_value'       => $discount_value,
					'est_profit_lift'      => $est_profit_lift,
					'est_revenue_lift'     => $est_revenue_lift,
					'status'               => self::STATUS_PENDING,
				)
			);
			if ( $id <= 0 ) {
				return null;
			}

			$this->proposals->insert_audit(
				$id,
				'',
				self::STATUS_PENDING,
				'system',
				'Proposal created from mined opportunity.'
			);
			return array(
				'id'      => $id,
				'created' => true,
			);
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Approve a pending proposal and drive it to an enabled bundle.
	 *
	 * Steps (each idempotent + audited):
	 *   1. pending -> approved (audit "Approved by merchant.").
	 *   2. Flip the source opportunity to the bundle action so the storefront
	 *      FBT / bundle surfaces treat the pair as a bundle. Best-effort: a
	 *      proposal whose opportunity was wiped (opportunity_id NULL) still
	 *      enables as a draft-then-enabled record, it just cannot re-flip the
	 *      opportunity.
	 *   3. approved -> draft -> enabled, with an audit row at each step.
	 *
	 * Idempotent: an already-enabled proposal short-circuits ok; an already
	 * rejected proposal returns ok=false with 'already_rejected'.
	 *
	 * @return array{ok:bool, status?:string, error?:string}
	 */
	public function approve( int $proposal_id, string $actor ): array {
		$proposal = $this->proposals->find( $proposal_id );
		if ( $proposal === null ) {
			return array(
				'ok'    => false,
				'error' => 'not_found',
			);
		}
		$status = self::resolve_status( (string) $proposal['status'] );

		if ( $status === self::STATUS_ENABLED ) {
			return array(
				'ok'     => true,
				'status' => self::STATUS_ENABLED,
			);
		}
		if ( $status === self::STATUS_REJECTED ) {
			return array(
				'ok'    => false,
				'error' => 'already_rejected',
			);
		}

		// pending -> approved
		if ( $status === self::STATUS_PENDING ) {
			$moved = $this->transition( $proposal_id, self::STATUS_APPROVED, $actor, 'Approved by merchant.' );
			if ( ! $moved['ok'] ) {
				return array(
					'ok'    => false,
					'error' => $moved['error'] ?? 'transition_failed',
				);
			}
		}

		// Wire the bundle: flip the source opportunity to the bundle action.
		$opportunity_id = $proposal['opportunity_id'];
		$bundle_note    = 'Enabled without a source opportunity.';
		if ( $opportunity_id !== null && (int) $opportunity_id > 0 ) {
			$flipped     = $this->opportunities->bulk_bundle( array( (int) $opportunity_id ) );
			$bundle_note = $flipped > 0
				? 'Source opportunity promoted to a bundle.'
				: 'Source opportunity could not be promoted; enabled as a draft.';
		}

		// approved -> draft -> enabled
		$to_draft = $this->transition( $proposal_id, self::STATUS_DRAFT, $actor, $bundle_note );
		if ( ! $to_draft['ok'] ) {
			return array(
				'ok'     => true,
				'status' => self::STATUS_DRAFT,
			);
		}
		$to_enabled = $this->transition( $proposal_id, self::STATUS_ENABLED, $actor, 'Bundle enabled.' );
		if ( ! $to_enabled['ok'] ) {
			return array(
				'ok'     => true,
				'status' => self::STATUS_DRAFT,
			);
		}
		return array(
			'ok'     => true,
			'status' => self::STATUS_ENABLED,
		);
	}

	/**
	 * Reject a proposal (pending | approved | draft -> rejected). Idempotent:
	 * an already-rejected proposal returns ok without a second audit row.
	 *
	 * @return array{ok:bool, from:string, to:string, error?:string}
	 */
	public function reject( int $proposal_id, string $actor, ?string $note = null ): array {
		$current = $this->proposals->find( $proposal_id );
		if ( $current !== null && self::resolve_status( (string) $current['status'] ) === self::STATUS_REJECTED ) {
			return array(
				'ok'   => true,
				'from' => self::STATUS_REJECTED,
				'to'   => self::STATUS_REJECTED,
			);
		}
		return $this->transition(
			$proposal_id,
			self::STATUS_REJECTED,
			$actor,
			$note ?? 'Rejected by merchant.'
		);
	}

	/**
	 * Enable a drafted proposal (draft -> enabled). Used by the admin page's
	 * "Enable bundle" action for a proposal that reached draft but is not yet
	 * enabled. Re-flips the source opportunity to the bundle action
	 * best-effort.
	 *
	 * @return array{ok:bool, from:string, to:string, error?:string}
	 */
	public function enable( int $proposal_id, string $actor ): array {
		$proposal = $this->proposals->find( $proposal_id );
		if ( $proposal !== null ) {
			$opportunity_id = $proposal['opportunity_id'];
			if ( $opportunity_id !== null && (int) $opportunity_id > 0 ) {
				$this->opportunities->bulk_bundle( array( (int) $opportunity_id ) );
			}
		}
		return $this->transition(
			$proposal_id,
			self::STATUS_ENABLED,
			$actor,
			'Bundle enabled by merchant.'
		);
	}

	/**
	 * Un-enable an enabled proposal (enabled -> draft). The merchant's "Disable
	 * bundle" action: the proposal drops back to a draft the merchant can later
	 * re-enable, and the caller tears down its bundle discount coupon so the
	 * discount stops auto-applying at the cart. Idempotent for a proposal that
	 * is already a draft (an illegal-move ok=false, which the page reads as a
	 * no-op). Returns ok=false (never throws) when the proposal is missing or
	 * the move is illegal.
	 *
	 * @return array{ok:bool, from:string, to:string, error?:string}
	 */
	public function disable( int $proposal_id, string $actor ): array {
		return $this->transition(
			$proposal_id,
			self::STATUS_DRAFT,
			$actor,
			'Bundle disabled by merchant.'
		);
	}
}
