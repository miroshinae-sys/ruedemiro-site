(function () {
  'use strict';

  var ends = Date.parse('2027-01-01T00:00:00+03:00');
  var seasonalNotice = document.querySelector('[data-december-dispatch]');
  var standardNotice = document.querySelector('[data-standard-dispatch]');
  var timer;

  function updateNotice() {
    var remaining = ends - Date.now();
    seasonalNotice.hidden = remaining <= 0;
    if (standardNotice) standardNotice.hidden = remaining > 0;
    window.clearTimeout(timer);
    if (remaining > 0) timer = window.setTimeout(updateNotice, Math.min(remaining, 2147483647));
  }

  if (seasonalNotice) {
    updateNotice();
    window.addEventListener('pageshow', updateNotice);
  }
})();
