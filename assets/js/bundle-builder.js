/**
 * Bundle Builder front-end behavior.
 *
 * Picks up every `.mbawoo-bb` root on the page, reads its
 * data-mbawoo-bb-config JSON blob, renders the togglable cards, keeps a
 * running subtotal + discount preview, and on CTA click POSTs every
 * selected product to WC's storefront add-to-cart endpoint
 * `/?wc-ajax=add_to_cart`.
 *
 * Vanilla JS by design: themes can't be assumed to ship jQuery, and
 * Block themes (Twenty Twenty-Four, Twenty Twenty-Five) drop it. The
 * file is small enough that minification doesn't move the needle.
 */
( function () {
	'use strict';

	function init() {
		var roots = document.querySelectorAll( '.mbawoo-bb[data-mbawoo-bb-config]' );
		for ( var i = 0; i < roots.length; i++ ) {
			boot( roots[ i ] );
		}
	}

	function boot( root ) {
		var raw = root.getAttribute( 'data-mbawoo-bb-config' );
		if ( ! raw ) {
			return;
		}
		var cfg;
		try {
			cfg = JSON.parse( raw );
		} catch ( e ) {
			return;
		}
		if ( ! cfg || ! Array.isArray( cfg.cards ) || cfg.cards.length === 0 ) {
			return;
		}

		// Normalize the type discriminator + per-type config so the rest
		// of the file can branch on cfg.type. Unknown / missing type
		// falls back to the legacy recommendations behavior.
		cfg.type = typeof cfg.type === 'string' ? cfg.type : 'recommendations';
		cfg.typeConfig = ( cfg.typeConfig && typeof cfg.typeConfig === 'object' ) ? cfg.typeConfig : {};

		var dom = {
			list:           root.querySelector( '[data-mbawoo-bb-list]' ),
			sub:            root.querySelector( '[data-mbawoo-bb-sub]' ),
			cta:            root.querySelector( '[data-mbawoo-bb-cta]' ),
			ctaLabel:       root.querySelector( '[data-mbawoo-bb-cta-label]' ),
			subtotal:       root.querySelector( '[data-mbawoo-bb-subtotal]' ),
			finalAmt:       root.querySelector( '[data-mbawoo-bb-final]' ),
			discountRow:    root.querySelector( '[data-mbawoo-bb-discount-row]' ),
			discountLabel:  root.querySelector( '[data-mbawoo-bb-discount-label]' ),
			discountAmount: root.querySelector( '[data-mbawoo-bb-discount-amount]' ),
			status:         root.querySelector( '[data-mbawoo-bb-status]' ),
			qtyRow:         root.querySelector( '[data-mbawoo-bb-qty-row]' ),
			qtyInput:       root.querySelector( '[data-mbawoo-bb-qty-input]' ),
			tiers:          root.querySelector( '[data-mbawoo-bb-tiers]' ),
			tiersBody:      root.querySelector( '[data-mbawoo-bb-tiers-body]' )
		};

		// State lives in the boot closure, every card handler reads +
		// mutates the same array. Closures are simpler than synthetic
		// events for this scope.
		var entries = cfg.cards.map( function ( c ) {
			return {
				productId: parseInt( c.productId, 10 ) || 0,
				title:     String( c.title || '' ),
				image:     String( c.image || '' ),
				price:     typeof c.price === 'number' ? c.price : parseFloat( c.price ) || 0,
				locked:    !! c.locked,
				selected:  !! c.selected,
				label:     String( c.label || '' )
			};
		} );

		setHeadlineCopy( cfg, dom );
		renderAllCards( cfg, dom, entries );
		setupVolumeBreaks( cfg, dom, entries );
		recalcTotals( cfg, dom, entries );
		wireCta( root, cfg, dom, entries );
	}

	function setHeadlineCopy( cfg, dom ) {
		if ( ! dom.sub ) {
			return;
		}
		var i18n = cfg.i18n || {};
		var tc = cfg.typeConfig || {};

		switch ( cfg.type ) {
			case 'byob':
				if ( i18n.byobPitch && tc.pickCount > 0 ) {
					dom.sub.textContent = i18n.byobPitch.replace( '%d', String( tc.pickCount ) );
					return;
				}
				break;
			case 'volume_breaks':
				if ( i18n.volumePitch ) {
					dom.sub.textContent = i18n.volumePitch;
					return;
				}
				break;
			case 'bogo':
				if ( i18n.bogoPitch ) {
					dom.sub.textContent = i18n.bogoPitch
						.replace( '%1$d', String( tc.buyQty || 1 ) )
						.replace( '%2$d', String( tc.getQty || 1 ) );
					return;
				}
				break;
			case 'virtual':
				if ( i18n.virtualPitch ) {
					dom.sub.textContent = i18n.virtualPitch;
					return;
				}
				break;
		}

		// recommendations (and any fallthrough): legacy copy.
		if ( cfg.discountPercent > 0 && cfg.minItems > 1 && i18n.pitch ) {
			dom.sub.textContent = i18n.pitch
				.replace( '%1$d', String( cfg.minItems ) )
				.replace( '%2$d', String( cfg.discountPercent ) )
				.replace( '%%', '%' );
		} else if ( i18n.pitchPlain ) {
			dom.sub.textContent = i18n.pitchPlain;
		}
	}

	/**
	 * Volume-breaks setup. Reveals the quantity stepper + tier table and
	 * wires the input so changing the quantity re-runs the totals. No-op
	 * for every other bundle type.
	 */
	function setupVolumeBreaks( cfg, dom, entries ) {
		if ( cfg.type !== 'volume_breaks' || ! dom.qtyRow || ! dom.qtyInput ) {
			return;
		}
		dom.qtyRow.removeAttribute( 'hidden' );

		var tiers = ( cfg.typeConfig && Array.isArray( cfg.typeConfig.tiers ) ) ? cfg.typeConfig.tiers : [];
		if ( tiers.length && dom.tiers && dom.tiersBody ) {
			dom.tiersBody.innerHTML = '';
			for ( var i = 0; i < tiers.length; i++ ) {
				var tr = document.createElement( 'tr' );
				tr.className = 'mbawoo-bb__tier';
				tr.setAttribute( 'data-min-qty', String( tiers[ i ].min_qty ) );
				var label = ( cfg.i18n && cfg.i18n.volumeTier )
					? cfg.i18n.volumeTier
						.replace( '%1$d', String( tiers[ i ].min_qty ) )
						.replace( '%2$d', String( tiers[ i ].discount_pct ) )
						.replace( '%%', '%' )
					: ( 'Buy ' + tiers[ i ].min_qty + ', save ' + tiers[ i ].discount_pct + '%' );
				var td = document.createElement( 'td' );
				td.textContent = label;
				tr.appendChild( td );
				dom.tiersBody.appendChild( tr );
			}
			dom.tiers.removeAttribute( 'hidden' );
		}

		dom.qtyInput.addEventListener( 'input', function () {
			recalcTotals( cfg, dom, entries );
		} );
		dom.qtyInput.addEventListener( 'change', function () {
			recalcTotals( cfg, dom, entries );
		} );
	}

	/**
	 * Resolve the active discount percent for a quantity, given the
	 * volume-break tiers (highest matching min_qty wins).
	 */
	function volumeDiscountFor( cfg, qty ) {
		var tiers = ( cfg.typeConfig && Array.isArray( cfg.typeConfig.tiers ) ) ? cfg.typeConfig.tiers : [];
		var pct = 0;
		for ( var i = 0; i < tiers.length; i++ ) {
			if ( qty >= tiers[ i ].min_qty && tiers[ i ].discount_pct > pct ) {
				pct = tiers[ i ].discount_pct;
			}
		}
		return pct;
	}

	function readQty( dom ) {
		if ( ! dom.qtyInput ) {
			return 1;
		}
		var q = parseInt( dom.qtyInput.value, 10 );
		return ( ! q || q < 1 ) ? 1 : q;
	}

	function renderAllCards( cfg, dom, entries ) {
		if ( ! dom.list ) {
			return;
		}
		dom.list.innerHTML = '';
		for ( var i = 0; i < entries.length; i++ ) {
			dom.list.appendChild( buildCard( cfg, dom, entries, entries[ i ] ) );
		}
	}

	function buildCard( cfg, dom, entries, entry ) {
		var li = document.createElement( 'li' );
		li.className = 'mbawoo-bb__item' +
			( entry.locked ? ' mbawoo-bb__item--locked' : '' ) +
			( entry.selected ? ' mbawoo-bb__item--selected' : '' );

		var media = document.createElement( 'div' );
		media.className = 'mbawoo-bb__media';
		if ( entry.image ) {
			var img = document.createElement( 'img' );
			img.src = entry.image;
			img.alt = '';
			img.loading = 'lazy';
			media.appendChild( img );
		} else {
			var ph = document.createElement( 'div' );
			ph.className = 'mbawoo-bb__media-placeholder';
			media.appendChild( ph );
		}
		li.appendChild( media );

		var body = document.createElement( 'div' );
		body.className = 'mbawoo-bb__body';

		if ( entry.label ) {
			var label = document.createElement( 'p' );
			label.className = 'mbawoo-bb__item-label';
			label.textContent = entry.label;
			body.appendChild( label );
		}

		var name = document.createElement( 'p' );
		name.className = 'mbawoo-bb__name';
		name.textContent = entry.title;
		body.appendChild( name );

		// BOGO gift card: strike the price + show the discounted amount,
		// and stamp a badge. The gift is identified by giftProductId.
		var isGift = cfg.type === 'bogo' &&
			cfg.typeConfig &&
			entry.productId === parseInt( cfg.typeConfig.giftProductId, 10 );

		var price = document.createElement( 'p' );
		price.className = 'mbawoo-bb__price';
		if ( isGift ) {
			var pct = parseInt( cfg.typeConfig.getDiscountPct, 10 ) || 0;
			var giftFinal = entry.price * ( 1 - pct / 100 );
			if ( pct >= 100 ) {
				price.innerHTML = '<s></s> <strong></strong>';
				price.querySelector( 's' ).textContent = formatMoney( cfg, entry.price );
				price.querySelector( 'strong' ).textContent = ( cfg.i18n && cfg.i18n.freeGift ) || 'Free';
			} else if ( pct > 0 ) {
				price.innerHTML = '<s></s> <strong></strong>';
				price.querySelector( 's' ).textContent = formatMoney( cfg, entry.price );
				price.querySelector( 'strong' ).textContent = formatMoney( cfg, giftFinal );
			} else {
				price.textContent = formatMoney( cfg, entry.price );
			}
		} else {
			price.textContent = formatMoney( cfg, entry.price );
		}
		body.appendChild( price );

		li.appendChild( body );

		if ( isGift ) {
			var giftBadge = document.createElement( 'span' );
			giftBadge.className = 'mbawoo-bb__gift-badge';
			giftBadge.textContent = ( cfg.i18n && cfg.i18n.gift ) || 'Gift';
			li.appendChild( giftBadge );
		} else if ( entry.locked ) {
			var locked = document.createElement( 'span' );
			locked.className = 'mbawoo-bb__locked-badge';
			locked.textContent = ( cfg.i18n && cfg.i18n.included ) || 'Included';
			li.appendChild( locked );
		} else {
			var toggle = document.createElement( 'label' );
			toggle.className = 'mbawoo-bb__toggle';
			var cb = document.createElement( 'input' );
			cb.type = 'checkbox';
			cb.className = 'mbawoo-bb__checkbox';
			cb.checked = !! entry.selected;
			var txt = document.createElement( 'span' );
			txt.textContent = ( cfg.i18n && cfg.i18n.add ) || 'Add';
			toggle.appendChild( cb );
			toggle.appendChild( txt );
			li.appendChild( toggle );

			cb.addEventListener( 'change', function () {
				entry.selected = !! cb.checked;
				li.classList.toggle( 'mbawoo-bb__item--selected', entry.selected );
				recalcTotals( cfg, dom, entries );
			} );
		}

		return li;
	}

	function recalcTotals( cfg, dom, entries ) {
		var i18n = cfg.i18n || {};
		var tc = cfg.typeConfig || {};

		// Compute selection + money per type. `state` carries the values
		// the shared render block below paints.
		var state;
		if ( cfg.type === 'volume_breaks' ) {
			state = computeVolumeBreaks( cfg, dom, entries );
		} else if ( cfg.type === 'byob' ) {
			state = computeByob( cfg, entries, tc );
		} else if ( cfg.type === 'bogo' ) {
			state = computeBogo( cfg, entries, tc );
		} else if ( cfg.type === 'virtual' ) {
			state = computeVirtual( cfg, entries );
		} else {
			state = computeRecommendations( cfg, entries );
		}

		if ( dom.subtotal ) {
			dom.subtotal.textContent = formatMoney( cfg, state.subtotal );
		}
		if ( dom.finalAmt ) {
			dom.finalAmt.textContent = formatMoney( cfg, state.finalAmt );
		}

		if ( dom.discountRow && dom.discountLabel && dom.discountAmount ) {
			if ( state.discountAmt > 0 && state.discountLabel ) {
				dom.discountLabel.textContent = state.discountLabel;
				dom.discountAmount.textContent = '-' + formatMoney( cfg, state.discountAmt );
				dom.discountRow.removeAttribute( 'hidden' );
			} else {
				dom.discountRow.setAttribute( 'hidden', 'hidden' );
			}
		}

		// Highlight the active volume tier row.
		if ( cfg.type === 'volume_breaks' && dom.tiersBody ) {
			var qty = readQty( dom );
			var activePct = volumeDiscountFor( cfg, qty );
			var rows = dom.tiersBody.querySelectorAll( '.mbawoo-bb__tier' );
			for ( var r = 0; r < rows.length; r++ ) {
				var minQty = parseInt( rows[ r ].getAttribute( 'data-min-qty' ), 10 ) || 0;
				var isActive = activePct > 0 && qty >= minQty &&
					volumeDiscountFor( cfg, qty ) === volumeDiscountFor( cfg, minQty );
				rows[ r ].classList.toggle( 'mbawoo-bb__tier--active', isActive );
			}
		}

		if ( dom.cta ) {
			if ( state.canAdd ) {
				dom.cta.removeAttribute( 'disabled' );
			} else {
				dom.cta.setAttribute( 'disabled', 'disabled' );
			}
		}

		if ( dom.ctaLabel ) {
			var base = cfg.ctaLabel || 'Add bundle to cart';
			if ( state.ctaSuffix ) {
				dom.ctaLabel.textContent = base + ' ' + state.ctaSuffix;
			} else {
				dom.ctaLabel.textContent = base;
			}
		}
	}

	/** Legacy recommendations: spend-discount once minItems are selected. */
	function computeRecommendations( cfg, entries ) {
		var i18n = cfg.i18n || {};
		var selectedCount = 0;
		var subtotal = 0;
		for ( var i = 0; i < entries.length; i++ ) {
			if ( entries[ i ].selected ) {
				selectedCount += 1;
				subtotal += entries[ i ].price;
			}
		}
		var discountActive = cfg.discountPercent > 0 && cfg.minItems > 0 && selectedCount >= cfg.minItems;
		var discountAmt = discountActive ? subtotal * ( cfg.discountPercent / 100 ) : 0;
		return {
			subtotal:      subtotal,
			discountAmt:   discountAmt,
			discountLabel: discountActive ? ( ( i18n.bundleSavings || 'Bundle discount' ) + ' (' + cfg.discountPercent + '%)' ) : '',
			finalAmt:      Math.max( 0, subtotal - discountAmt ),
			canAdd:        selectedCount >= 1,
			ctaSuffix:     countSuffix( i18n, selectedCount )
		};
	}

	/** BYOB: pick N for a fixed bundle price (or multi-add when price 0). */
	function computeByob( cfg, entries, tc ) {
		var i18n = cfg.i18n || {};
		var pickCount = parseInt( tc.pickCount, 10 ) || 0;
		var bundlePrice = typeof tc.bundlePrice === 'number' ? tc.bundlePrice : parseFloat( tc.bundlePrice ) || 0;
		var selectedCount = 0;
		var subtotal = 0;
		for ( var i = 0; i < entries.length; i++ ) {
			if ( entries[ i ].selected ) {
				selectedCount += 1;
				subtotal += entries[ i ].price;
			}
		}
		var met = pickCount <= 0 || selectedCount >= pickCount;
		var finalAmt = subtotal;
		var discountAmt = 0;
		var discountLabel = '';
		if ( bundlePrice > 0 && met ) {
			finalAmt = bundlePrice;
			discountAmt = Math.max( 0, subtotal - bundlePrice );
			discountLabel = i18n.bundlePrice || 'Bundle price';
		}
		var suffix = '';
		if ( pickCount > 0 && i18n.byobProgress ) {
			suffix = i18n.byobProgress
				.replace( '%1$d', String( selectedCount ) )
				.replace( '%2$d', String( pickCount ) );
		}
		return {
			subtotal:      subtotal,
			discountAmt:   discountAmt,
			discountLabel: discountLabel,
			finalAmt:      Math.max( 0, finalAmt ),
			canAdd:        met && selectedCount >= 1,
			ctaSuffix:     suffix
		};
	}

	/** Volume breaks: tiered discount on qty of the source product. */
	function computeVolumeBreaks( cfg, dom, entries ) {
		var i18n = cfg.i18n || {};
		var unit = entries.length ? entries[ 0 ].price : 0;
		var qty = readQty( dom );
		var subtotal = unit * qty;
		var pct = volumeDiscountFor( cfg, qty );
		var discountAmt = subtotal * ( pct / 100 );
		return {
			subtotal:      subtotal,
			discountAmt:   discountAmt,
			discountLabel: pct > 0 ? ( ( i18n.youSave || 'You save' ) + ' (' + pct + '%)' ) : '',
			finalAmt:      Math.max( 0, subtotal - discountAmt ),
			canAdd:        qty >= 1,
			ctaSuffix:     qty > 1 && i18n.many_items ? i18n.many_items.replace( '%d', String( qty ) ) : ''
		};
	}

	/**
	 * BOGO: buyQty of the source plus getQty of the gift, the gift units
	 * discounted by getDiscountPct. Quantity-aware so the totals match the
	 * lines buildPicks() adds and the discount the cart charges.
	 */
	function computeBogo( cfg, entries, tc ) {
		var i18n = cfg.i18n || {};
		var pct = parseInt( tc.getDiscountPct, 10 ) || 0;
		var buyQty = parseInt( tc.buyQty, 10 ) || 1;
		var getQty = parseInt( tc.getQty, 10 ) || 1;
		var sourcePrice = entries.length ? entries[ 0 ].price : 0;
		var giftPrice = entries.length > 1 ? entries[ 1 ].price : sourcePrice;
		var subtotal = sourcePrice * buyQty + giftPrice * getQty;
		var discountAmt = giftPrice * getQty * ( pct / 100 );
		return {
			subtotal:      subtotal,
			discountAmt:   discountAmt,
			discountLabel: discountAmt > 0 ? ( ( i18n.youSave || 'You save' ) + ' (' + pct + '%)' ) : '',
			finalAmt:      Math.max( 0, subtotal - discountAmt ),
			canAdd:        true,
			ctaSuffix:     ''
		};
	}

	/** Virtual bundle: add all components, no discount. */
	function computeVirtual( cfg, entries ) {
		var i18n = cfg.i18n || {};
		var subtotal = 0;
		for ( var i = 0; i < entries.length; i++ ) {
			subtotal += entries[ i ].price;
		}
		return {
			subtotal:      subtotal,
			discountAmt:   0,
			discountLabel: '',
			finalAmt:      subtotal,
			canAdd:        entries.length >= 1,
			ctaSuffix:     countSuffix( i18n, entries.length )
		};
	}

	function countSuffix( i18n, count ) {
		if ( count === 1 && i18n.one_item ) {
			return i18n.one_item;
		}
		if ( count > 1 && i18n.many_items ) {
			return i18n.many_items.replace( '%d', String( count ) );
		}
		return '';
	}

	/**
	 * On CTA click, post every selected entry to WC's storefront
	 * add-to-cart endpoint one at a time. We use the wc-ajax route
	 * (`/?wc-ajax=add_to_cart`) because it's the same path Woo's
	 * "Add to cart" buttons use, so cart fragments / mini-cart updates
	 * fire automatically.
	 *
	 * Serial requests (not Promise.all) so the WC cart-session lock
	 * does not bite, and so a single failed item does not lose the
	 * rest.
	 */
	function wireCta( root, cfg, dom, entries ) {
		if ( ! dom.cta ) {
			return;
		}
		dom.cta.addEventListener( 'click', function () {
			if ( dom.cta.hasAttribute( 'disabled' ) ) {
				return;
			}
			var picks = buildPicks( cfg, dom, entries );
			if ( picks.length === 0 ) {
				return;
			}

			dom.cta.setAttribute( 'disabled', 'disabled' );
			if ( dom.ctaLabel ) {
				dom.ctaLabel.textContent = ( cfg.i18n && cfg.i18n.adding ) || 'Adding';
			}
			if ( dom.status ) {
				dom.status.textContent = '';
			}

			// Tell the server what was picked first, so the cart charges the
			// discount shown here (Storefront\BundleBuilderDiscount).
			claimThenAdd( cfg, entries, picks, function ( err ) {
				if ( err ) {
					if ( dom.ctaLabel ) {
						dom.ctaLabel.textContent = ( cfg.i18n && cfg.i18n.tryAgain ) || 'Try again';
					}
					dom.cta.removeAttribute( 'disabled' );
					if ( dom.status ) {
						dom.status.textContent = String( err );
					}
					return;
				}
				// Success: redirect to WC's cart page so the merchant's
				// theme cart UI takes over. The wc-ajax response also
				// fires `wc_fragment_refresh` style updates for mini-carts.
				var cartUrl = guessCartUrl();
				if ( cartUrl ) {
					window.location.href = cartUrl;
				} else {
					window.location.reload();
				}
			} );
		} );
	}

	/**
	 * Build the { productId, quantity } picks to add to cart for the
	 * active bundle type:
	 *   recommendations / byob / virtual  every selected card, qty 1
	 *   volume_breaks                     the source product x chosen qty
	 *   bogo                              source x buyQty + gift x getQty
	 */
	function buildPicks( cfg, dom, entries ) {
		var tc = cfg.typeConfig || {};

		if ( cfg.type === 'volume_breaks' ) {
			if ( ! entries.length ) {
				return [];
			}
			return [ { productId: entries[ 0 ].productId, quantity: readQty( dom ) } ];
		}

		if ( cfg.type === 'bogo' ) {
			var buyQty = parseInt( tc.buyQty, 10 ) || 1;
			var getQty = parseInt( tc.getQty, 10 ) || 1;
			var giftId = parseInt( tc.giftProductId, 10 ) || 0;
			var sourceId = entries.length ? entries[ 0 ].productId : 0;
			var picks = [];
			if ( sourceId ) {
				picks.push( { productId: sourceId, quantity: buyQty } );
			}
			if ( giftId && giftId !== sourceId ) {
				picks.push( { productId: giftId, quantity: getQty } );
			} else if ( giftId === sourceId && sourceId ) {
				// Same-SKU BOGO: fold the gift qty into the source line.
				picks[ 0 ].quantity = buyQty + getQty;
			}
			return picks;
		}

		// recommendations / byob / virtual: one line per selected card.
		return entries
			.filter( function ( e ) { return e.selected; } )
			.map( function ( e ) { return { productId: e.productId, quantity: 1 }; } );
	}

	/**
	 * Post the picks to the bundle-claim endpoint, then add them to the
	 * cart. The claim carries product ids and quantities only: the server
	 * prices the discount itself from the saved bundle settings. A failed
	 * claim does not block the add.
	 */
	function claimThenAdd( cfg, entries, picks, done ) {
		var sourceId = entries.length ? entries[ 0 ].productId : 0;
		var body = new URLSearchParams();
		body.append( 'type', String( cfg.type ) );
		body.append( 'source_id', String( sourceId ) );
		picks.forEach( function ( pick ) {
			body.append( 'items[' + pick.productId + ']', String( pick.quantity && pick.quantity > 0 ? pick.quantity : 1 ) );
		} );
		var next = function () {
			addPicksSerially( picks, 0, done );
		};
		fetch( window.location.origin + window.location.pathname + '?wc-ajax=mbawoo_bundle_claim', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
			body: body
		} ).then( next, next );
	}

	function addPicksSerially( picks, index, done ) {
		if ( index >= picks.length ) {
			done( null );
			return;
		}
		var pick = picks[ index ];
		var url = window.location.origin + window.location.pathname + '?wc-ajax=add_to_cart';
		var body = new URLSearchParams();
		body.append( 'product_id', String( pick.productId ) );
		body.append( 'quantity', String( pick.quantity && pick.quantity > 0 ? pick.quantity : 1 ) );

		fetch( url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'X-Requested-With': 'XMLHttpRequest',
				'Accept': 'application/json'
			},
			body: body
		} ).then( function ( r ) {
			if ( ! r.ok ) {
				throw new Error( 'add_to_cart failed: ' + r.status );
			}
			return r.json().catch( function () { return {}; } );
		} ).then( function () {
			addPicksSerially( picks, index + 1, done );
		} ).catch( function ( err ) {
			done( err && err.message ? err.message : 'add_to_cart failed' );
		} );
	}

	/**
	 * Best-effort cart URL resolution. WC injects `wc_cart_fragments_params`
	 * with a `cart_url` field on every storefront page; if it's not
	 * there (Block-theme storefront, custom theme without WC scripts)
	 * we fall back to the conventional /cart/ path.
	 */
	function guessCartUrl() {
		if ( window.wc_cart_fragments_params && window.wc_cart_fragments_params.cart_url ) {
			return window.wc_cart_fragments_params.cart_url;
		}
		if ( window.wc_add_to_cart_params && window.wc_add_to_cart_params.cart_url ) {
			return window.wc_add_to_cart_params.cart_url;
		}
		return '/cart/';
	}

	/**
	 * Format a price float using the WC locale config the server
	 * embedded in the data attribute. Mirrors wc_price() output without
	 * a round-trip.
	 */
	function formatMoney( cfg, amount ) {
		var c = cfg.currency || {};
		var decimals = typeof c.decimals === 'number' ? c.decimals : 2;
		var ds = c.decimalSeparator || '.';
		var ts = c.thousandSeparator || ',';
		var symbol = c.symbol || '$';
		var pos = c.position || 'left';

		var negative = amount < 0;
		var n = Math.abs( amount ).toFixed( decimals );
		var parts = n.split( '.' );
		var whole = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, ts );
		var formatted = parts.length > 1 ? whole + ds + parts[ 1 ] : whole;

		var withSym;
		switch ( pos ) {
			case 'right':       withSym = formatted + symbol; break;
			case 'left_space':  withSym = symbol + ' ' + formatted; break;
			case 'right_space': withSym = formatted + ' ' + symbol; break;
			case 'left':
			default:            withSym = symbol + formatted; break;
		}
		return negative ? '-' + withSym : withSym;
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
