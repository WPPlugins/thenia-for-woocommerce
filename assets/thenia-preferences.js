/**
 * 1.3.0 (#200) «Οι προτιμήσεις του πελάτη» — only on the store's preferences page (class-thenia-preferences.php).
 * Shows the kids' questions only with «Παιδικά» checked, and only the categories of the checked groups; «Όλες» and the
 * single categories exclude each other. No request, no cookie: the form posts itself.
 */
(function () {
	var root = document.getElementById('thenia-preferences');
	if (!root) return;
	var tags = (window.theniaPreferences && window.theniaPreferences.tags) || {};
	var q = function (sel) { return Array.prototype.slice.call(root.querySelectorAll(sel)); };
	var groups = q('[data-thenia-group]');
	var kids = root.querySelector('[data-thenia-kids]');
	var all = root.querySelector('[data-thenia-all]');
	var cats = q('[data-thenia-category]');

	function visibleTags() {
		var out = {};
		var add = function (list) { (list || []).forEach(function (t) { out[t] = true; }); };
		var kidsOn = false;
		groups.forEach(function (g) {
			if (!g.checked) return;
			if (g.value === 'kids') kidsOn = true;
			else add(tags[g.value]);
		});
		if (kidsOn) {
			var boy = root.querySelector('[data-thenia-kid="boy"]');
			var girl = root.querySelector('[data-thenia-kid="girl"]');
			var b = boy && boy.checked, gl = girl && girl.checked;
			add(b && !gl ? tags.boy : gl && !b ? tags.girl : tags.kids);
		}
		return { tags: out, kids: kidsOn };
	}

	function refresh() {
		var v = visibleTags();
		if (kids) kids.style.display = v.kids ? '' : 'none';
		cats.forEach(function (c) {
			var label = c.closest('[data-thenia-tags]');
			var mine = (label && label.getAttribute('data-thenia-tags') || '').split(' ');
			var show = mine.some(function (t) { return v.tags[t]; });
			if (label) label.style.display = show ? '' : 'none';
			if (!show) c.checked = false;
		});
	}

	root.addEventListener('change', function (e) {
		var el = e.target;
		if (el === all && all.checked) cats.forEach(function (c) { c.checked = false; });
		if (el.hasAttribute && el.hasAttribute('data-thenia-category') && el.checked && all) all.checked = false;
		if (all && !cats.some(function (c) { return c.checked; })) all.checked = true;
		refresh();
	});
	refresh();
})();
