(function () {
	'use strict';

	function renumber(table, field) {
		table.querySelectorAll('.kartonometr-component-row').forEach(function (row, index) {
			row.querySelectorAll('select, input').forEach(function (input) {
				var part = input.name.match(/\[(material|type|grams)\]$/);
				if (part) {
					input.name = field + '[' + index + '][' + part[1] + ']';
				}
			});
		});
	}

	document.addEventListener('click', function (event) {
		var add = event.target.closest('.kartonometr-add-row');
		var remove = event.target.closest('.kartonometr-remove-row');

		if (add) {
			var wrap = add.closest('form, .postbox, .inside') || document;
			var table = wrap.querySelector('.kartonometr-components');
			if (!table) {
				return;
			}
			var rows = table.querySelectorAll('.kartonometr-component-row');
			var clone = rows[rows.length - 1].cloneNode(true);
			clone.querySelectorAll('input').forEach(function (input) {
				input.value = '';
			});
			table.querySelector('tbody').appendChild(clone);
			renumber(table, add.dataset.field);
		}

		if (remove) {
			var table2 = remove.closest('.kartonometr-components');
			var row = remove.closest('.kartonometr-component-row');
			if (!table2 || !row) {
				return;
			}
			if (table2.querySelectorAll('.kartonometr-component-row').length > 1) {
				row.remove();
			} else {
				row.querySelectorAll('input').forEach(function (input) {
					input.value = '';
				});
			}
		}
	});
})();
