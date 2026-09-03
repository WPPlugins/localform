/**
 * The Copy button on Settings - Support.
 *
 * Standalone and jQuery-free: it is the only script that screen needs, and
 * admin.js next door returns immediately on any page that is not the form
 * builder.
 */
(function () {
  "use strict";

  var strings =
    (window.localform_site_report && window.localform_site_report.strings) || {};

  function copyText(text) {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      return navigator.clipboard.writeText(text);
    }

    // execCommand is the only route on a non-secure origin, where the
    // clipboard API is not exposed at all - which is a plain HTTP wp-admin,
    // not a rare case.
    return new Promise(function (resolve, reject) {
      var tmp = document.createElement("textarea");
      tmp.value = text;
      tmp.style.position = "fixed";
      tmp.style.opacity = "0";
      document.body.appendChild(tmp);
      tmp.select();

      var ok = false;
      try {
        ok = document.execCommand("copy");
      } catch (e) {
        ok = false;
      }

      document.body.removeChild(tmp);
      if (ok) {
        resolve();
      } else {
        reject();
      }
    });
  }

  document.addEventListener("DOMContentLoaded", function () {
    var button = document.getElementById("localform-site-report-copy");
    if (!button) {
      return;
    }

    var field = document.getElementById(button.getAttribute("data-target"));
    if (!field) {
      return;
    }

    // Clicking the report selects the whole of it, so the keyboard route is
    // one keystroke for anyone who prefers it - and the only route left if the
    // browser refuses the clipboard below.
    field.addEventListener("focus", function () {
      field.select();
    });

    var original = button.textContent;
    var timer = null;

    function say(message) {
      button.textContent = message;
      window.clearTimeout(timer);
      timer = window.setTimeout(function () {
        button.textContent = original;
      }, 2000);
    }

    button.addEventListener("click", function () {
      copyText(field.value).then(
        function () {
          say(strings.copied || "Copied");
        },
        function () {
          // Nothing was copied, so leave the report selected: the keyboard
          // route still works and now takes one keystroke.
          field.focus();
          field.select();
          say(strings.failed || "Press Ctrl+C to copy");
        }
      );
    });
  });
})();
