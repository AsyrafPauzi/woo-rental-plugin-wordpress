/**
 * Car rental: datetime Flatpickr, availability colours, live booking summary.
 */
(function () {
	'use strict';

	var DAY_MS = 86400000;

	function $(sel, ctx) {
		return (ctx || document).querySelector(sel);
	}

	function $all(sel, ctx) {
		return [].slice.call((ctx || document).querySelectorAll(sel));
	}

	function fmtMoney(amount) {
		var cfg = window.wcreCarRentalBooking || {};
		var sym = cfg.currencySymbol || '';
		var n = parseFloat(amount);
		if (isNaN(n)) {
			n = 0;
		}
		return sym + n.toFixed(2);
	}

	function findLoc(name) {
		var locs = (window.wcreCarRentalBooking && window.wcreCarRentalBooking.locations) || [];
		for (var i = 0; i < locs.length; i++) {
			if (locs[i].name === name) {
				return locs[i];
			}
		}
		return null;
	}

	function countBillableDays(pu, ret) {
		if (!pu || !ret || ret <= pu) {
			return 0;
		}
		return Math.max(1, Math.ceil((ret - pu) / DAY_MS));
	}

	function recalcSummary() {
		var cfg = window.wcreCarRentalBooking;
		if (!cfg) {
			return;
		}
		var puIn = $('#wcre_pickup_datetime');
		var rtIn = $('#wcre_return_datetime');
		var linesEl = $('#wcre-summary-lines');
		var totalEl = $('#wcre-summary-total');
		if (!linesEl || !totalEl) {
			return;
		}

		var pu = puIn && puIn._flatpickr ? puIn._flatpickr.selectedDates[0] : null;
		var rt = rtIn && rtIn._flatpickr ? rtIn._flatpickr.selectedDates[0] : null;
		var days = pu && rt ? countBillableDays(pu, rt) : 0;

		var pickName = $('#wcre_pickup_location') ? $('#wcre_pickup_location').value : '';
		var retName = $('#wcre_return_location') ? $('#wcre_return_location').value : '';
		var pickLoc = findLoc(pickName);
		var retLoc = findLoc(retName);
		var locFee = (pickLoc ? parseFloat(pickLoc.pickup_fee) || 0 : 0) + (retLoc ? parseFloat(retLoc.return_fee) || 0 : 0);

		var baseDaily = parseFloat(cfg.baseDaily) || 0;
		var baseTotal = days > 0 ? baseDaily * days : 0;

		var addonsSum = 0;
		$all('.wcre-addon-qty').forEach(function (input) {
			var wrap = input.closest('.wcre-booking-addon');
			if (!wrap) {
				return;
			}
			var q = parseInt(input.value, 10) || 0;
			if (q < 1) {
				return;
			}
			var price = parseFloat(wrap.getAttribute('data-price')) || 0;
			var perDay = wrap.getAttribute('data-per-day') === '1';
			var line = perDay ? price * days * q : price * q;
			addonsSum += line;
		});

		var insLine = 0;
		var insRadio = $('input[name="wcre_insurance_id"]:checked');
		if (insRadio) {
			insLine = (parseFloat(insRadio.getAttribute('data-price-day')) || 0) * days;
		}

		var dep = (cfg.deposit && parseFloat(cfg.deposit.price)) || 0;

		var total = baseTotal + locFee + addonsSum + insLine + dep;

		var html = '';
		if (days > 0) {
			html += '<li>' + (cfg.i18n && cfg.i18n.base ? cfg.i18n.base : 'Vehicle rental') + ' (' + days + 'd × ' + fmtMoney(baseDaily) + '): <strong>' + fmtMoney(baseTotal) + '</strong></li>';
		}
		if (locFee > 0) {
			html += '<li>' + (cfg.i18n && cfg.i18n.locationFees ? cfg.i18n.locationFees : 'Location fees') + ': <strong>' + fmtMoney(locFee) + '</strong></li>';
		}
		if (addonsSum > 0) {
			html += '<li>' + (cfg.i18n && cfg.i18n.addons ? cfg.i18n.addons : 'Add-ons') + ': <strong>' + fmtMoney(addonsSum) + '</strong></li>';
		}
		if (insLine > 0) {
			html += '<li>' + (cfg.i18n && cfg.i18n.insurance ? cfg.i18n.insurance : 'Insurance') + ': <strong>' + fmtMoney(insLine) + '</strong></li>';
		}
		if (dep > 0) {
			html += '<li>' + (cfg.i18n && cfg.i18n.deposit ? cfg.i18n.deposit : 'Deposit') + ': <strong>' + fmtMoney(dep) + '</strong></li>';
		}

		linesEl.innerHTML = html || '<li>' + (cfg.i18n && cfg.i18n.selectDates ? cfg.i18n.selectDates : 'Select dates to see pricing.') + '</li>';
		totalEl.textContent = fmtMoney(total);
	}

	function styleDay(dObj, dStr, fp, dayElem) {
		if (dayElem.classList.contains('flatpickr-disabled')) {
			dayElem.classList.add('wcre-fp-unavailable');
		} else {
			dayElem.classList.add('wcre-fp-available');
		}
	}

	function init() {
		var cfg = window.wcreCarRentalBooking;
		if (!cfg || typeof flatpickr === 'undefined') {
			return;
		}

		var pu = document.getElementById('wcre_pickup_datetime');
		var rt = document.getElementById('wcre_return_datetime');
		if (!pu || !rt) {
			return;
		}

		var disableList = cfg.unavailableDates || [];

		var fpRet = flatpickr(rt, {
			enableTime: true,
			dateFormat: 'Y-m-d H:i',
			time_24hr: true,
			minDate: 'today',
			disable: disableList,
			onDayCreate: styleDay,
			onChange: function () {
				recalcSummary();
			},
		});

		flatpickr(pu, {
			enableTime: true,
			dateFormat: 'Y-m-d H:i',
			time_24hr: true,
			minDate: 'today',
			disable: disableList,
			onDayCreate: styleDay,
			onChange: function (sel) {
				if (sel && sel.length) {
					fpRet.set('minDate', sel[0]);
					if (fpRet.selectedDates.length && fpRet.selectedDates[0] < sel[0]) {
						fpRet.setDate(sel[0], false);
					}
				}
				recalcSummary();
			},
		});

		['wcre_pickup_location', 'wcre_return_location'].forEach(function (id) {
			var el = document.getElementById(id);
			if (el) {
				el.addEventListener('change', recalcSummary);
			}
		});

		document.addEventListener('change', function (e) {
			if (e.target && e.target.name === 'wcre_insurance_id') {
				recalcSummary();
			}
		});
		document.addEventListener('input', function (e) {
			if (e.target && e.target.classList.contains('wcre-addon-qty')) {
				recalcSummary();
			}
		});

		recalcSummary();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
