// Sanctum Sheets - /admin/history.php behaviour (VISUAL-SPEC §8.4). No dependencies, nothing persisted.
//
// * Picking an A or B radio applies the pair at once (submits the GET form). Without JS the `Compare` button does it.
(function () {
  'use strict';

  var form = document.getElementById('sheet-history-pick');
  if (!form) return;
  form.addEventListener('change', function (e) {
    var t = e.target;
    if (t && t.type === 'radio' && (t.name === 'a' || t.name === 'b')) {
      if (typeof form.requestSubmit === 'function') form.requestSubmit();
      else form.submit();
    }
  });
})();
