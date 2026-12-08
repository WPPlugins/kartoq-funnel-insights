(function () {
	'use strict';

	if (typeof window.kartoqConfig !== 'object' || !window.kartoqConfig.endpoint) {
		return;
	}

	var cfg = window.kartoqConfig;
	var sentErrors = {};

	function sendEvent(payload) {
		var body = JSON.stringify(payload);
		if (navigator.sendBeacon) {
			try {
				var blob = new Blob([body], { type: 'application/json' });
				navigator.sendBeacon(cfg.endpoint, blob);
				return;
			} catch (e) {
				// Fallback to fetch below.
			}
		}

		if (window.fetch) {
			window.fetch(cfg.endpoint, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: body,
				keepalive: true,
				credentials: 'same-origin'
			}).catch(function () {});
		}
	}

	function oncePerTab(key) {
		try {
			if (window.sessionStorage.getItem(key)) {
				return false;
			}
			window.sessionStorage.setItem(key, '1');
			return true;
		} catch (e) {
			return true;
		}
	}

	function observeBlockCheckoutErrors() {
		if (!cfg.trackCheckoutError || typeof window.MutationObserver !== 'function') {
			return;
		}

		var checkNodes = function () {
			var selectors = [
				'.wc-block-components-notice-banner.is-error .wc-block-components-notice-banner__content',
				'.wc-block-components-validation-error p',
				'.woocommerce-error li'
			];
			selectors.forEach(function (sel) {
				var nodes = document.querySelectorAll(sel);
				for (var i = 0; i < nodes.length; i++) {
					var text = (nodes[i].textContent || '').trim();
					if (text && !sentErrors[text]) {
						sentErrors[text] = true;
						sendEvent({
							type: 'checkout_error',
							message: text.slice(0, 220),
							source: sel.indexOf('wc-block') !== -1 ? 'block_checkout' : 'classic_checkout'
						});
					}
				}
			});
		};

		var observer = new MutationObserver(checkNodes);
		observer.observe(document.body, { childList: true, subtree: true });
	}

	function init() {
		if (cfg.pageType === 'product' && cfg.productId > 0) {
			if (oncePerTab('kq_pv_' + cfg.productId)) {
				sendEvent({
					type: 'product_view',
					product_id: cfg.productId
				});
			}
		} else if (cfg.pageType === 'checkout') {
			if (oncePerTab('kq_chk_start')) {
				sendEvent({
					type: 'checkout_start'
				});
			}
			observeBlockCheckoutErrors();
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
