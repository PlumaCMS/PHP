<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

/** Narrows a docs navigation to the titles that match what is typed (COLLECTION-SPEC.md, COL-13). */
final class Filter
{
	public const PATH = '/pluma/filter.js';

	public const SCRIPT = <<<'JS'
(function () {
  document.querySelectorAll('nav.sidebar input.filter').forEach(function (input) {
    var nav = input.closest('nav');
    var none = nav.querySelector('.filter-none');
    input.hidden = false;
    input.addEventListener('input', function () {
      var wanted = input.value.trim().toLowerCase();
      var found = 0;
      nav.querySelectorAll('ul').forEach(function (list) {
        var shown = 0;
        list.querySelectorAll('li').forEach(function (item) {
          item.hidden = item.textContent.toLowerCase().indexOf(wanted) === -1;
          shown += item.hidden ? 0 : 1;
        });
        list.hidden = shown === 0;
        var heading = list.previousElementSibling;
        if (heading && heading.tagName === 'P') { heading.hidden = list.hidden; }
        found += shown;
      });
      none.hidden = found > 0;
    });
  });
})();

JS;
}
