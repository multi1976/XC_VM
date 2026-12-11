/*
 * Expiry date picker for lines, MAG and Enigma2 devices (single and mass edit).
 *
 * flatpickr alone left an expired line easy to save unchanged: moving to
 * another month in the calendar does not change the date until a day is
 * clicked, and nothing showed what would be saved. Here:
 *   - moving to another month or year moves the chosen date with it (same day,
 *     same time), so the field always shows what the calendar shows;
 *   - "+1 month", "+3 months", "+6 months" and "+1 year" extend from the later
 *     of now and the current expiry (an expired line counts from now);
 *   - "Apply" closes the calendar on the date shown;
 *   - a line under the field says what will be saved and when it expires
 *     ("in 32 days", "expired 3 days ago").
 *
 * xcExpiryPicker(inputOrSelector, { dateFormat: 'Y-m-d H:i:S' }) returns the
 * flatpickr instance (or null when flatpickr is not loaded). Labels can be
 * translated through window.XC_EXPIRY_I18N.
 */
(function () {
    'use strict';

    var T = Object.assign({
        apply: 'Apply',
        month: '+1 month',
        months3: '+3 months',
        months6: '+6 months',
        year: '+1 year',
        saved: 'Will be saved as',
        inDays: 'expires in %d days',
        today: 'expires today',
        expired: 'already expired (%d days ago)',
        none: 'No date set'
    }, window.XC_EXPIRY_I18N || {});

    function pad(n) { return (n < 10 ? '0' : '') + n; }

    /** The same day and time in another month, clamped to that month's last day. */
    function moveTo(date, year, month) {
        var last = new Date(year, month + 1, 0).getDate();
        return new Date(year, month, Math.min(date.getDate(), last), date.getHours(), date.getMinutes(), date.getSeconds());
    }

    function addMonths(date, n) {
        var m = date.getMonth() + n;
        return moveTo(date, date.getFullYear() + Math.floor(m / 12), ((m % 12) + 12) % 12);
    }

    window.xcExpiryPicker = function (target, options) {
        var input = typeof target === 'string' ? document.querySelector(target) : target;
        if (!input || !window.flatpickr) {
            return null;
        }
        options = options || {};
        var hint = document.createElement('div');
        hint.className = 'form-text xc-expiry-hint';
        input.insertAdjacentElement('afterend', hint);

        var fp;
        var describe = function () {
            var d = fp && fp.selectedDates[0];
            if (!d || input.disabled) {
                hint.textContent = input.disabled ? '' : T.none;
                hint.classList.remove('text-danger', 'text-warning');
                return;
            }
            var days = Math.round((d.getTime() - Date.now()) / 86400000);
            var when = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
            var rel = days > 0 ? T.inDays.replace('%d', days) : (d.getTime() >= Date.now() ? T.today : T.expired.replace('%d', Math.abs(days)));
            hint.textContent = T.saved + ': ' + when + ' \u00b7 ' + rel;
            hint.classList.toggle('text-danger', d.getTime() < Date.now());
            hint.classList.toggle('text-warning', d.getTime() >= Date.now() && days < 3);
        };

        var extend = function (n) {
            var base = fp.selectedDates[0];
            var now = new Date();
            if (!base || base < now) {
                base = now;
            }
            fp.setDate(addMonths(base, n), true);
            fp.jumpToDate(fp.selectedDates[0]);
        };

        // Moving the calendar moves the date: what the calendar shows is what is saved.
        var follow = function () {
            var d = fp.selectedDates[0];
            if (!d || (d.getFullYear() === fp.currentYear && d.getMonth() === fp.currentMonth)) {
                return;
            }
            fp.setDate(moveTo(d, fp.currentYear, fp.currentMonth), true);
        };

        fp = window.flatpickr(input, Object.assign({
            enableTime: true,
            time_24hr: true,
            allowInput: true,
            dateFormat: 'Y-m-d H:i:S',
            onMonthChange: function () { follow(); },
            onYearChange: function () { follow(); },
            onChange: function () { describe(); },
            onClose: function () { describe(); },
            onReady: function (sel, str, inst) {
                if (!inst.calendarContainer) {
                    return; // the phone's own date picker (flatpickr's mobile mode) has its own buttons
                }
                var bar = document.createElement('div');
                bar.className = 'xc-expiry-bar d-flex flex-wrap gap-1 p-2 border-top';
                [[T.month, 1], [T.months3, 3], [T.months6, 6], [T.year, 12]].forEach(function (b) {
                    var btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'btn btn-sm btn-label-secondary';
                    btn.textContent = b[0];
                    btn.addEventListener('click', function () { extend(b[1]); });
                    bar.appendChild(btn);
                });
                var ok = document.createElement('button');
                ok.type = 'button';
                ok.className = 'btn btn-sm btn-primary ms-auto';
                ok.textContent = T.apply;
                ok.addEventListener('click', function () {
                    if (!inst.selectedDates.length) {
                        inst.setDate(inst.now, true);
                    }
                    inst.close();
                });
                bar.appendChild(ok);
                inst.calendarContainer.appendChild(bar);
            }
        }, options));

        input.addEventListener('input', function () { describe(); });
        // The never-expire switch disables the field: the hint follows it.
        new MutationObserver(describe).observe(input, { attributes: true, attributeFilter: ['disabled'] });
        describe();
        return fp;
    };
})();
