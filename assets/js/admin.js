(function () {
	'use strict';

	function renderTrendChart(container) {
		var raw = container.getAttribute('data-series');
		if (!raw) {
			return;
		}

		var data;
		try {
			data = JSON.parse(raw);
		} catch (e) {
			return;
		}

		if (!Array.isArray(data) || data.length === 0) {
			return;
		}

		var width = 820;
		var height = 220;
		var padL = 42;
		var padR = 16;
		var padT = 18;
		var padB = 28;
		var innerW = width - padL - padR;
		var innerH = height - padT - padB;

		var maxViews = 1;
		var maxOrders = 1;
		data.forEach(function (d) {
			if (d.product_views > maxViews) maxViews = d.product_views;
			if (d.orders_completed > maxOrders) maxOrders = d.orders_completed;
		});

		var stepX = data.length > 1 ? innerW / (data.length - 1) : innerW;

		var viewPoints = [];
		var orderPoints = [];
		data.forEach(function (d, i) {
			var x = padL + i * stepX;
			var yV = padT + innerH - (d.product_views / maxViews) * innerH;
			var yO = padT + innerH - (d.orders_completed / maxOrders) * innerH;
			viewPoints.push(x.toFixed(1) + ',' + yV.toFixed(1));
			orderPoints.push(x.toFixed(1) + ',' + yO.toFixed(1));
		});

		var firstDate = data[0].date;
		var midDate = data[Math.floor(data.length / 2)].date;
		var lastDate = data[data.length - 1].date;

		var svg =
			'<svg viewBox="0 0 ' + width + ' ' + height + '" class="kartoq-svg-chart" role="img" aria-label="Daily views and orders chart">' +
			'<line x1="' + padL + '" y1="' + (padT + innerH) + '" x2="' + (width - padR) + '" y2="' + (padT + innerH) + '" stroke="#dcdcde" stroke-width="1"/>' +
			'<line x1="' + padL + '" y1="' + padT + '" x2="' + (width - padR) + '" y2="' + padT + '" stroke="#f0f0f1" stroke-width="1"/>' +
			'<polyline fill="none" stroke="#2563eb" stroke-width="2.5" points="' + viewPoints.join(' ') + '"/>' +
			'<polyline fill="none" stroke="#059669" stroke-width="2.5" points="' + orderPoints.join(' ') + '"/>' +
			'<text x="' + padL + '" y="' + (height - 6) + '" font-size="11" fill="#646970">' + firstDate + '</text>' +
			'<text x="' + (padL + innerW / 2) + '" y="' + (height - 6) + '" text-anchor="middle" font-size="11" fill="#646970">' + midDate + '</text>' +
			'<text x="' + (width - padR) + '" y="' + (height - 6) + '" text-anchor="end" font-size="11" fill="#646970">' + lastDate + '</text>' +
			'<text x="4" y="' + (padT + 8) + '" font-size="11" fill="#2563eb">' + maxViews + '</text>' +
			'<text x="4" y="' + (padT + innerH) + '" font-size="11" fill="#646970">0</text>' +
			'</svg>' +
			'<div class="kartoq-chart-legend">' +
			'<span><i style="background:#2563eb"></i> Product Views (max ' + maxViews + ')</span>' +
			'<span><i style="background:#059669"></i> Completed Orders (max ' + maxOrders + ')</span>' +
			'</div>';

		container.innerHTML = svg;
	}

	document.addEventListener('DOMContentLoaded', function () {
		var chart = document.getElementById('kartoq-trend-chart');
		if (chart) {
			renderTrendChart(chart);
		}
	});
})();
