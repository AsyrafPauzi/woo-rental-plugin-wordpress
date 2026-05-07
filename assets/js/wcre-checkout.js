/**
 * Checkout: wallet + points session updates → update_checkout.
 */
(function ($) {
	'use strict';

	function parseFloatSafe(v) {
		var n = parseFloat(v);
		return isNaN(n) ? 0 : n;
	}

	function panelData($p) {
		return {
			subtotal: parseFloatSafe($p.data('subtotal')),
			walletMax: parseFloatSafe($p.data('wallet-max')),
			pointsMax: parseFloatSafe($p.data('points-max')),
		};
	}

	function capAmount(which, amount, $p) {
		var d = panelData($p);
		var sub = d.subtotal;
		var other = 0;
		if (which === 'wallet') {
			other = parseFloatSafe($('#wcre_co_points_cur').val());
		} else {
			other = parseFloatSafe($('#wcre_co_wallet_cur').val());
		}
		var room = Math.max(0, sub - other);
		amount = Math.max(0, amount);
		amount = Math.min(amount, room);
		if (which === 'wallet') {
			amount = Math.min(amount, d.walletMax);
		} else {
			amount = Math.min(amount, d.pointsMax);
		}
		return Math.max(0, amount);
	}

	function showMsg(text, ok) {
		var $m = $('#wcre-checkout-panel-msg');
		if (!$m.length) {
			return;
		}
		$m.html(
			'<span class="' +
				(ok ? 'wcre-pro-msg--ok' : 'wcre-pro-msg--err') +
				'">' +
				text +
				'</span>'
		);
	}

	function postWallet(amount, cb) {
		$.post(
			wcreCheckout.ajaxUrl,
			{
				action: 'wcre_set_checkout_wallet',
				security: wcreCheckout.nonceWallet,
				amount: amount,
			},
			cb
		);
	}

	function postPoints(amount, cb) {
		$.post(
			wcreCheckout.ajaxUrl,
			{
				action: 'wcre_set_checkout_points',
				security: wcreCheckout.noncePoints,
				amount: amount,
			},
			cb
		);
	}

	function bindOnce() {
		if (bindOnce.done || typeof wcreCheckout === 'undefined') {
			return;
		}
		bindOnce.done = true;

		$(document.body).on('click', '#wcre_co_points_apply', function (e) {
			e.preventDefault();
			var $btn = $(this);
			var $p = $('#wcre-checkout-panel');
			var v = capAmount(
				'points',
				parseFloatSafe($('#wcre_co_points_cur').val()),
				$p
			);
			$('#wcre_co_points_cur').val(v.toFixed(2));
			$btn.prop('disabled', true);
			postPoints(v, function (r) {
				$btn.prop('disabled', false);
				if (r && r.success) {
					showMsg(
						wcreCheckout.strings && wcreCheckout.strings.applied
							? wcreCheckout.strings.applied
							: 'Applied.',
						true
					);
				} else {
					showMsg(
						(r && r.data && r.data.message) || 'Error',
						false
					);
				}
				$(document.body).trigger('update_checkout');
			});
		});

		$(document.body).on('click', '#wcre_co_wallet_apply', function (e) {
			e.preventDefault();
			var $btn = $(this);
			var $p = $('#wcre-checkout-panel');
			var v = capAmount(
				'wallet',
				parseFloatSafe($('#wcre_co_wallet_cur').val()),
				$p
			);
			$('#wcre_co_wallet_cur').val(v.toFixed(2));
			$btn.prop('disabled', true);
			postWallet(v, function (r) {
				$btn.prop('disabled', false);
				if (r && r.success) {
					showMsg(
						wcreCheckout.strings && wcreCheckout.strings.applied
							? wcreCheckout.strings.applied
							: 'Applied.',
						true
					);
				} else {
					showMsg(
						(r && r.data && r.data.message) || 'Error',
						false
					);
				}
				$(document.body).trigger('update_checkout');
			});
		});

		$(document.body).on('click', '#wcre_co_points_max', function (e) {
			e.preventDefault();
			var $p = $('#wcre-checkout-panel');
			var v = capAmount('points', panelData($p).pointsMax, $p);
			$('#wcre_co_points_cur').val(v.toFixed(2));
		});

		$(document.body).on('click', '#wcre_co_wallet_max', function (e) {
			e.preventDefault();
			var $p = $('#wcre-checkout-panel');
			var v = capAmount('wallet', panelData($p).walletMax, $p);
			$('#wcre_co_wallet_cur').val(v.toFixed(2));
		});
	}

	$(bindOnce);
})(jQuery);
