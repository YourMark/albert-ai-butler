/**
 * Info Popover
 *
 * Opens and closes the server-rendered info control (.albert-tip), returns
 * focus, and keeps the box on screen. Its look is shared with the React one in
 * albert-primitives.css.
 *
 * @package Albert
 * @since   1.0.0
 */
(function() {
	var sel = '.albert-tip__trigger[aria-expanded="true"]';

	function closeAll() {
		document.querySelectorAll(sel).forEach(function(t) {
			t.setAttribute('aria-expanded', 'false');
			var p = t.nextElementSibling;
			if (p) p.hidden = true;
		});
	}

	// What core's Popover does for the React control.
	function keepOnScreen(popover) {
		var margin = 16;
		popover.style.removeProperty('--albert-tip-shift');
		popover.classList.remove('is-above');

		var box = popover.getBoundingClientRect();
		var width = document.documentElement.clientWidth;
		var shift = Math.min(0, width - margin - box.right) || Math.max(0, margin - box.left);
		if (shift) popover.style.setProperty('--albert-tip-shift', shift + 'px');

		// Core's toolbar covers the top of the screen, except on phones, where it scrolls away.
		var bar = document.getElementById('wpadminbar');
		var top = bar && getComputedStyle(bar).position === 'fixed' ? bar.offsetHeight : 0;
		var trigger = popover.previousElementSibling.getBoundingClientRect();
		if (box.bottom > window.innerHeight && trigger.top - top > box.height + margin) {
			popover.classList.add('is-above');
		}
	}

	document.addEventListener('click', function(e) {
		var trigger = e.target.closest('.albert-tip__trigger');
		if (trigger) {
			var popover = trigger.nextElementSibling;
			if (!popover || !popover.classList.contains('albert-tip__popover')) return;
			var isOpen = trigger.getAttribute('aria-expanded') === 'true';
			closeAll();
			if (!isOpen) {
				trigger.setAttribute('aria-expanded', 'true');
				popover.hidden = false;
				keepOnScreen(popover);
			}
			return;
		}
		if (!e.target.closest('.albert-tip__popover')) {
			closeAll();
		}
	});

	window.addEventListener('resize', function() {
		var open = document.querySelector(sel);
		if (open) keepOnScreen(open.nextElementSibling);
	});

	document.addEventListener('keydown', function(e) {
		if (e.key === 'Escape') {
			var open = document.querySelector(sel);
			closeAll();
			if (open) open.focus();
		}
	});
})();
