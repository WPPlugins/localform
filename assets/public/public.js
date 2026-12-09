(function () {
  "use strict";

  // Fetches a challenge provider's script once per page, whichever form asked
  // for it first, and hands back the API object it defines. Explicit render
  // mode: nothing appears anywhere until a form puts a widget on screen.
  var captchaScripts = {};

  /**
   * The label a submit button goes back to once it has stopped saying
   * "Submitting...". Read off the button itself: the label is per form, and a
   * page can hold two forms whose buttons say different things - the
   * localized fallback only ever carries the first form's.
   */
  function submitLabel(button) {
    return (
      (button && button.getAttribute("data-label")) ||
      localform_public.submit ||
      "Register"
    );
  }

  function loadCaptcha(config, callback) {
    var existing = window[config.global];
    if (existing && existing.render) {
      callback(existing);
      return;
    }

    var waiters = captchaScripts[config.global];
    if (waiters) {
      waiters.push(callback);
      return;
    }

    captchaScripts[config.global] = [callback];

    function ready() {
      var api = window[config.global];
      var queued = captchaScripts[config.global] || [];
      captchaScripts[config.global] = [];
      queued.forEach(function (fn) {
        fn(api && api.render ? api : null);
      });
    }

    var script = document.createElement("script");
    script.src =
      config.script +
      (config.script.indexOf("?") === -1 ? "?" : "&") +
      "render=explicit";
    script.async = true;
    script.defer = true;
    script.onerror = ready;
    script.onload = function () {
      // Both providers define their global as the script runs, but neither
      // promises it: poll briefly rather than render into nothing.
      var tries = 0;
      (function wait() {
        if (
          (window[config.global] && window[config.global].render) ||
          tries > 40
        ) {
          ready();
          return;
        }
        tries++;
        window.setTimeout(wait, 50);
      })();
    };

    document.head.appendChild(script);
  }

  document.addEventListener("DOMContentLoaded", function () {
    var forms = document.querySelectorAll(".localform-form");

    forms.forEach(function (form) {
      var goToStep = null;
      var formId = form.getAttribute("data-form-id");

      // A range input's value is otherwise invisible: the output beside it
      // shows the number the handle is on. Purely visual - the input already
      // announces its own value to a screen reader, which is why the output
      // is aria-hidden in the markup.
      form
        .querySelectorAll(".localform-slider-input")
        .forEach(function (slider) {
          var output = slider.parentNode.querySelector(
            ".localform-slider-value",
          );
          if (!output) return;

          var show = function () {
            output.textContent = slider.value;
          };

          slider.addEventListener("input", show);
          show();
        });

      // A constant-sum question adds up as it is filled in, so somebody can
      // see how far off the total they are without submitting to find out.
      // The server checks the sum regardless; this only saves a round trip.
      form.querySelectorAll(".localform-allocation").forEach(function (table) {
        var sumEl = (table.parentNode || form).querySelector(
          ".localform-allocation-sum",
        );
        if (!sumEl) return;

        var inputs = table.querySelectorAll(".localform-allocation-input");
        var target = parseFloat(table.getAttribute("data-total"));

        var retotal = function () {
          var sum = 0;
          inputs.forEach(function (input) {
            var amount = parseFloat(input.value);
            if (!isNaN(amount)) sum += amount;
          });

          // Rounded to shake off floating-point dust like 99.99999999999999,
          // then back to a number so a whole total reads as "100", not "100.00".
          sum = Math.round(sum * 100) / 100;
          sumEl.textContent = String(sum);
          var parent = sumEl.closest(".localform-allocation-total");
          if (parent) {
            parent.classList.toggle("is-complete", sum === target);
            parent.classList.toggle("is-over", sum > target);
          }
        };

        inputs.forEach(function (input) {
          input.addEventListener("input", retotal);
        });
        retotal();
      });

      // Submission token: proves a browser ran this script, and carries a
      // server-signed issue time so the backend can tell a three-second fill
      // from a three-millisecond one. Fetched rather than printed into the
      // markup, so a full-page cache never serves a stale one.
      var token = null;
      var tokenWaiters = [];
      var tokenPending = false;

      // Whether this particular form asks for a token. A form can override
      // the site setting, so the answer travels on the element rather than in
      // the page-wide config; markup cached from before that attribute
      // existed falls back to the site setting.
      var tokenEnabled = form.hasAttribute("data-bot-token")
        ? form.getAttribute("data-bot-token") === "1"
        : !!localform_public.token_enabled;

      // A challenge, if one is ever asked for. Nothing is loaded and nothing
      // is rendered until a submission comes back saying one is needed.
      var captcha = {
        config: null,
        widgetId: null,
        token: null,
        loading: false,
      };

      function fetchToken(callback) {
        if (callback) tokenWaiters.push(callback);
        if (tokenPending) return;
        tokenPending = true;

        var data = new FormData();
        data.append("action", localform_public.token_action);
        data.append("form_id", formId);
        data.append("nonce", localform_public.nonce);

        var request = new XMLHttpRequest();
        request.open("POST", localform_public.ajax_url, true);
        request.setRequestHeader("X-Requested-With", "XMLHttpRequest");

        function done() {
          tokenPending = false;
          var waiters = tokenWaiters;
          tokenWaiters = [];
          waiters.forEach(function (fn) {
            fn();
          });
        }

        request.onload = function () {
          try {
            var response = JSON.parse(request.responseText);
            if (response.success && response.data && response.data.token) {
              token = response.data.token;
            }
          } catch (e) {
            // Leave the token unset; the submit path below still goes ahead
            // rather than trapping the visitor behind a failed request.
          }
          done();
        };

        request.onerror = done;
        request.send(data);
      }

      if (tokenEnabled) fetchToken();

      form.addEventListener("submit", function (event) {
        event.preventDefault();

        var messages = form.querySelector(".localform-messages");
        var submitButton = form.querySelector(".localform-submit");
        var retriedAfterExpiry = false;

        clearErrors(form);
        messages.className = "localform-messages";
        setLiveRole(messages, false);
        messages.textContent = "";
        submitButton.disabled = true;
        submitButton.textContent =
          localform_public.submitting || "Submitting...";

        // No token yet - the request is still in flight, or the one at startup
        // failed. Wait for one rather than posting without it. fetchToken()
        // folds this into the in-flight request when there is one, and send()
        // runs either way, so a token endpoint that stays down surfaces as a
        // rejection rather than a form that never submits.
        if (tokenEnabled && !token) {
          fetchToken(send);
          return;
        }

        send();

        function send() {
          var formData = new FormData(form);
          formData.append("action", "localform_submit");
          formData.append("form_id", formId);
          formData.append("nonce", localform_public.nonce);
          if (token) formData.append(localform_public.token_field, token);
          if (captcha.token && captcha.config) {
            formData.append(captcha.config.field, captcha.token);
          }

          var request = new XMLHttpRequest();
          request.open("POST", localform_public.ajax_url, true);
          request.setRequestHeader("X-Requested-With", "XMLHttpRequest");

          request.onload = function () {
            try {
              var response = JSON.parse(request.responseText);
            } catch (e) {
              submitButton.disabled = false;
              submitButton.textContent = submitLabel(submitButton);
              showError(
                messages,
                localform_public.error ||
                  "Something went wrong. Please try again.",
              );
              return;
            }

            // The page sat open longer than a token stays valid. Get a new one
            // and resend once, so a slow filler never sees an error at all.
            if (
              !response.success &&
              response.data &&
              response.data.code === "token_expired" &&
              !retriedAfterExpiry
            ) {
              retriedAfterExpiry = true;
              token = null;
              fetchToken(send);
              return;
            }

            submitButton.disabled = false;
            submitButton.textContent = submitLabel(submitButton);

            if (response.success) {
              if (response.data && response.data.redirect_url) {
                window.location.href = response.data.redirect_url;
              } else if (response.data && response.data.client_token) {
                submitButton.disabled = true;
                submitButton.textContent =
                  localform_public.processing ||
                  "Processing your registration...";
                showProcessing(
                  messages,
                  localform_public.processing ||
                    "Processing your registration...",
                );
                pollStatus(
                  form,
                  messages,
                  submitButton,
                  response.data.client_token,
                  response.data.message,
                );
              } else {
                form.reset();
                if (goToStep) goToStep(0);
                showSuccess(messages, response.data.message);
                // Start the clock again for anyone filling the form a second time.
                if (tokenEnabled) {
                  token = null;
                  fetchToken();
                }
                // A solved challenge is spent: the next submission from this
                // page starts over rather than replaying the same token.
                captcha.token = null;
                resetCaptcha();
              }
            } else {
              // The submission was otherwise fine, but this client has to
              // prove it is a person first. The widget is put on screen now,
              // and solving it resends what was already filled in.
              if (response.data && response.data.code === "captcha_required") {
                showCaptcha(response.data);
                return;
              }

              if (response.data && response.data.errors) {
                Object.keys(response.data.errors).forEach(function (fieldName) {
                  var input = form.querySelector(
                    '[name="localform[' +
                      fieldName +
                      ']"], [name="localform[' +
                      fieldName +
                      '][]"]',
                  );
                  // Compound fields (e.g. a date range's [start]/[end] pair)
                  // don't match either pattern above - fall back to the field
                  // wrapper itself, which core always tags with data-field-name.
                  var fieldEl = input
                    ? input.closest(".localform-field")
                    : form.querySelector(
                        '.localform-field[data-field-name="' + fieldName + '"]',
                      );
                  var errorContainer = fieldEl
                    ? fieldEl.querySelector(".localform-field-error")
                    : null;
                  if (input) {
                    input.setAttribute("aria-invalid", "true");
                  } else if (fieldEl) {
                    fieldEl
                      .querySelectorAll("input, select, textarea")
                      .forEach(function (el) {
                        el.setAttribute("aria-invalid", "true");
                      });
                  }
                  if (errorContainer) {
                    errorContainer.textContent =
                      response.data.errors[fieldName];
                  }
                });
                if (goToStep) {
                  var firstInvalid = form.querySelector(
                    '[aria-invalid="true"]',
                  );
                  if (firstInvalid) {
                    var errorStep = firstInvalid.closest(".localform-step");
                    if (errorStep) {
                      var allSteps = form.querySelectorAll(".localform-step");
                      var errStepIdx = Array.prototype.indexOf.call(
                        allSteps,
                        errorStep,
                      );
                      if (errStepIdx !== -1) goToStep(errStepIdx);
                    }
                  }
                }
              }
              showError(
                messages,
                response.data.message || "Please correct the errors below.",
              );
            }
          };

          request.onerror = function () {
            submitButton.disabled = false;
            submitButton.textContent = submitLabel(submitButton);
            showError(
              messages,
              localform_public.error ||
                "Something went wrong. Please try again.",
            );
          };

          request.send(formData);
        }

        // Put a challenge on screen and, once it is solved, resend what was
        // already filled in. The provider's script is fetched here and
        // nowhere else: a visitor who never trips the spam checks never loads
        // a byte of it.
        function showCaptcha(data) {
          var config = captcha.config || data.captcha;

          if (!config || !config.script || !config.site_key) {
            showError(
              messages,
              data.message ||
                localform_public.error ||
                "Something went wrong. Please try again.",
            );
            return;
          }

          captcha.config = config;
          showError(messages, config.message || data.message);

          loadCaptcha(config, function (api) {
            if (!api) return;

            var slot = form.querySelector(".localform-captcha-slot");
            if (!slot) return;

            // Already on screen - either rendered here on an earlier attempt,
            // or printed into the page by a form that challenges every
            // submission. Either way the answer it holds is spent.
            if (captcha.widgetId !== null || slot.querySelector("iframe")) {
              resetCaptcha();
              return;
            }

            captcha.widgetId = api.render(
              slot.appendChild(document.createElement("div")),
              {
                sitekey: config.site_key,
                callback: function (solved) {
                  captcha.token = solved;
                  submitButton.disabled = true;
                  submitButton.textContent =
                    localform_public.submitting || "Submitting...";
                  send();
                },
              },
            );
          });
        }

        function resetCaptcha() {
          var api = captcha.config ? window[captcha.config.global] : null;

          if (!api || !api.reset) return;

          try {
            api.reset(captcha.widgetId === null ? undefined : captcha.widgetId);
          } catch (e) {
            // A widget the provider has already torn down; nothing to reset.
          }
        }
      });

      // Multi-step navigation
      var stepEls = form.querySelectorAll(".localform-step");
      if (stepEls.length > 1) {
        var currentStepIdx = 0;
        var progressBar = form.querySelector(".localform-progress-bar");
        var stepCurrentEl = form.querySelector(".localform-step-current");

        var updateProgress = function () {
          var pct = Math.round(((currentStepIdx + 1) / stepEls.length) * 100);
          if (progressBar) progressBar.style.width = pct + "%";
          if (stepCurrentEl) stepCurrentEl.textContent = currentStepIdx + 1;
        };

        var validateStep = function (stepEl) {
          var inputs = stepEl.querySelectorAll(
            'input:not([type="hidden"]), select, textarea',
          );
          var firstInvalidInput = null;
          inputs.forEach(function (inp) {
            if (!inp.checkValidity()) {
              inp.setAttribute("aria-invalid", "true");
              var fieldEl = inp.closest(".localform-field");
              if (fieldEl) {
                var errEl = fieldEl.querySelector(".localform-field-error");
                if (errEl) errEl.textContent = inp.validationMessage;
              }
              if (!firstInvalidInput) firstInvalidInput = inp;
            }
          });
          if (firstInvalidInput) {
            firstInvalidInput.focus();
            return false;
          }
          return true;
        };

        goToStep = function (index) {
          stepEls[currentStepIdx].hidden = true;
          stepEls[currentStepIdx].classList.remove("is-active");
          currentStepIdx = index;
          stepEls[currentStepIdx].hidden = false;
          stepEls[currentStepIdx].classList.add("is-active");
          updateProgress();
          var wrapper = form.closest(".localform-wrapper");
          if (wrapper) {
            // Gliding the page is motion like any other: jump instead for a
            // visitor who has asked their system to reduce it.
            var reduceMotion =
              window.matchMedia &&
              window.matchMedia("(prefers-reduced-motion: reduce)").matches;
            wrapper.scrollIntoView({
              behavior: reduceMotion ? "auto" : "smooth",
              block: "start",
            });
          }
        };

        stepEls.forEach(function (stepEl, stepIdx) {
          var nextBtn = stepEl.querySelector(".localform-btn-next");
          var backBtn = stepEl.querySelector(".localform-btn-back");

          if (nextBtn) {
            nextBtn.addEventListener("click", function () {
              if (validateStep(stepEl)) goToStep(stepIdx + 1);
            });
          }

          if (backBtn) {
            backBtn.addEventListener("click", function () {
              goToStep(stepIdx - 1);
            });
          }
        });

        updateProgress();
      }
    });

    function clearErrors(form) {
      var inputs = form.querySelectorAll("input, select, textarea");
      inputs.forEach(function (input) {
        input.removeAttribute("aria-invalid");
      });

      var errors = form.querySelectorAll(".localform-field-error");
      errors.forEach(function (error) {
        error.textContent = "";
      });
    }

    // innerHTML, not textContent: the success message and the closed message
    // are written in the builder's rich-text editor, and every message that
    // reaches here is authored on the server - either one of those two, run
    // through wp_kses_post on save, or a translated string of our own. Field
    // errors, which are the only messages shaped by what a visitor typed,
    // still go in as text (see clearErrors and the errors loop above).
    // The messages box is one element reused for progress, success and
    // failure, so it cannot keep a single live-region role: a rejected
    // submission is an alert and has to interrupt, while "submitting..." is a
    // status and must not.
    function setLiveRole(container, assertive) {
      container.setAttribute("role", assertive ? "alert" : "status");
      container.setAttribute("aria-live", assertive ? "assertive" : "polite");
    }

    function showSuccess(container, message) {
      container.classList.add("localform-success");
      setLiveRole(container, false);
      container.innerHTML = message;
      container.focus();
    }

    function showError(container, message) {
      container.classList.add("localform-error");
      setLiveRole(container, true);
      container.innerHTML = message;
      container.focus();
    }

    function showProcessing(container, message) {
      container.className = "localform-messages localform-processing";
      setLiveRole(container, false);
      container.textContent = message;
    }

    function pollStatus(
      form,
      messages,
      submitButton,
      clientToken,
      successMessage,
    ) {
      var attempts = 0;
      var maxAttempts = localform_public.poll_attempts || 30;
      var interval = localform_public.poll_interval || 1500;

      function tick() {
        ++attempts;

        if (attempts > maxAttempts) {
          finishSuccess();
          return;
        }

        var data = new FormData();
        data.append("action", localform_public.status_action);
        data.append("nonce", localform_public.status_nonce);
        data.append("client_token", clientToken);

        var request = new XMLHttpRequest();
        request.open("POST", localform_public.ajax_url, true);
        request.setRequestHeader("X-Requested-With", "XMLHttpRequest");

        request.onload = function () {
          try {
            var response = JSON.parse(request.responseText);
          } catch (e) {
            finishSuccess();
            return;
          }

          if (response.success && response.data) {
            if (response.data.redirect_url) {
              window.location.href = response.data.redirect_url;
              return;
            }

            if (response.data.status === "failed") {
              finishSuccess();
              return;
            }
          }

          setTimeout(tick, interval);
        };

        request.onerror = function () {
          finishSuccess();
        };

        request.send(data);
      }

      function finishSuccess() {
        submitButton.disabled = false;
        submitButton.textContent = submitLabel(submitButton);
        form.reset();
        showSuccess(messages, successMessage);
      }

      setTimeout(tick, interval);
    }
  });
})();
