(function () {
  "use strict";

  document.addEventListener("DOMContentLoaded", function () {
    var forms = document.querySelectorAll(".localform-form");

    forms.forEach(function (form) {
      var goToStep = null;

      form.addEventListener("submit", function (event) {
        event.preventDefault();

        var messages = form.querySelector(".localform-messages");
        var submitButton = form.querySelector(".localform-submit");
        var formId = form.getAttribute("data-form-id");

        clearErrors(form);
        messages.className = "localform-messages";
        messages.textContent = "";
        submitButton.disabled = true;
        submitButton.textContent =
          localform_public.submitting || "Submitting...";

        var formData = new FormData(form);
        formData.append("action", "localform_submit");
        formData.append("form_id", formId);
        formData.append("nonce", localform_public.nonce);

        var request = new XMLHttpRequest();
        request.open("POST", localform_public.ajax_url, true);
        request.setRequestHeader("X-Requested-With", "XMLHttpRequest");

        request.onload = function () {
          submitButton.disabled = false;
          submitButton.textContent = localform_public.submit || "Register";

          try {
            var response = JSON.parse(request.responseText);
          } catch (e) {
            showError(
              messages,
              localform_public.error ||
                "Something went wrong. Please try again.",
            );
            return;
          }

          if (response.success) {
            if (response.data && response.data.redirect_url) {
              window.location.href = response.data.redirect_url;
            } else if (response.data && response.data.client_token) {
              submitButton.disabled = true;
              submitButton.textContent =
                localform_public.processing || "Processing your registration...";
              showProcessing(
                messages,
                localform_public.processing || "Processing your registration...",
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
            }
          } else {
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
                  errorContainer.textContent = response.data.errors[fieldName];
                }
              });
              if (goToStep) {
                var firstInvalid = form.querySelector('[aria-invalid="true"]');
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
          submitButton.textContent = localform_public.submit || "Register";
          showError(
            messages,
            localform_public.error || "Something went wrong. Please try again.",
          );
        };

        request.send(formData);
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
          if (wrapper)
            wrapper.scrollIntoView({ behavior: "smooth", block: "start" });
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

    function showSuccess(container, message) {
      container.classList.add("localform-success");
      container.textContent = message;
      container.focus();
    }

    function showError(container, message) {
      container.classList.add("localform-error");
      container.textContent = message;
      container.focus();
    }

    function showProcessing(container, message) {
      container.className = "localform-messages localform-processing";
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
        submitButton.textContent = localform_public.submit || "Register";
        form.reset();
        showSuccess(messages, successMessage);
      }

      setTimeout(tick, interval);
    }
  });
})();
