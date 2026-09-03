/**
 * Preview - the form as a visitor gets it, without leaving the builder.
 *
 * The whole builder form is posted to the server, which shapes it exactly as a
 * save would and renders it through the front-end renderer. So the preview is
 * never a second drawing of a form that has to be kept in step with the real
 * one: it is the real one, of unsaved edits, handed back as a standalone
 * document for the frame.
 *
 * The frame is the point. wp-admin styles every input on the page, and an
 * inline preview would both inherit that styling and add a second set of named
 * inputs to the form the next save posts.
 *
 * Two places show it. The eye in the top bar swaps the Questions canvas for it,
 * full width. The Design tab keeps one standing beside the design controls, so
 * a colour is picked against the thing it changes. Both are the same renderer
 * against the same endpoint - only what opens them differs.
 */
(function ($) {
  "use strict";

  $(function () {
    var $builder = $(".localform-edit-page");
    if (!$builder.length) {
      return;
    }

    var $form = $builder.find("form").first();
    var $canvas = $builder.find("#localform-builder-canvas");
    var config = window.localform_preview || {};
    var strings = config.strings || {};

    // -------------------------------------------------------------------
    // A stage: the bar, the notices and the frame that shows one render.
    // -------------------------------------------------------------------

    /**
     * Wire up one preview stage.
     *
     * @param {jQuery} $stage Element holding the frame, status and notices.
     * @return {{render: Function, clear: Function}} Its controls.
     */
    function createStage($stage) {
      var $frame = $stage.find(".localform-preview-frame");
      var $status = $stage.find(".localform-preview-status");
      var $notices = $stage.find(".localform-preview-notices");
      var request = null;

      function say(message) {
        $status.text(message || "").prop("hidden", !message);
      }

      function showNotices(notices) {
        if (!notices.length) {
          return;
        }

        notices.forEach(function (notice) {
          $("<p/>", {
            class: "localform-preview-notice",
            text: notice,
          }).appendTo($notices);
        });

        $notices.prop("hidden", false);
      }

      function render() {
        if (request) {
          request.abort();
        }

        $frame.prop("hidden", true);
        $notices.prop("hidden", true).empty();
        say(strings.loading || "Building the preview...");

        var payload = new FormData($form[0]);
        payload.append("action", config.action || "localform_preview_form");
        payload.append("nonce", config.nonce || "");

        request = $.ajax({
          url: config.ajax_url || window.ajaxurl,
          method: "POST",
          data: payload,
          processData: false,
          contentType: false,
        });

        request
          .done(function (response) {
            if (!response || !response.success || !response.data) {
              say(strings.error || "The preview could not be built.");
              return;
            }

            showNotices(response.data.notices || []);

            // The frame only counts as ready once the document it was handed
            // has loaded; until then the old preview would be on screen under
            // a status line saying it was building a new one.
            $frame.one("load", function () {
              say("");
              $frame.prop("hidden", false);
            });

            $frame.attr("srcdoc", response.data.html);
          })
          .fail(function (xhr, textStatus) {
            if (textStatus === "abort") {
              return;
            }
            say(strings.error || "The preview could not be built.");
          })
          .always(function () {
            request = null;
          });
      }

      // Let go of the rendered document rather than leaving a form - and the
      // public script running inside it - alive behind something hidden.
      function clear() {
        if (request) {
          request.abort();
          request = null;
        }

        $frame.removeAttr("srcdoc").prop("hidden", true);
        say("");
      }

      $stage.on("click", ".localform-preview-width", function () {
        var $button = $(this);

        $stage
          .find(".localform-preview-width")
          .removeClass("is-active")
          .attr("aria-pressed", "false");
        $button.addClass("is-active").attr("aria-pressed", "true");

        $stage
          .find(".localform-preview-stage")
          .attr("data-width", $button.data("width"));
      });

      return { render: render, clear: clear };
    }

    // -------------------------------------------------------------------
    // The eye in the top bar: preview instead of the Questions canvas.
    // -------------------------------------------------------------------

    var $preview = $builder.find("#localform-preview");
    var $toggle = $builder.find("#localform-preview-btn");

    if ($preview.length && $toggle.length) {
      var stage = createStage($preview);
      var isOpen = false;

      // The canvas sits behind whichever full-canvas view is open, and comes
      // back once none is. Derived from what is on screen rather than set by
      // each view in turn: opening one straight from another would otherwise
      // leave the canvas showing through, because the view standing down runs
      // after the view taking over.
      var syncCanvas = function () {
        $canvas.prop(
          "hidden",
          $builder.find(".localform-canvas-view").not("[hidden]").length > 0,
        );
      };

      var setOpen = function (open) {
        isOpen = open;
        $preview.prop("hidden", !open);
        $toggle
          .toggleClass("is-active", open)
          .attr("aria-pressed", open ? "true" : "false");

        if (!open) {
          syncCanvas();
          stage.clear();
          return;
        }

        // The preview lives in the Questions panel, which has to be the open
        // one for the frame to have a size to lay itself out in.
        $builder
          .find('.localform-builder-tab[data-tab="questions"]')
          .not(".is-active")
          .trigger("click");

        // Tells the other full-canvas views - the diagram, and anything an
        // add-on has added - to stand down, since they share the canvas slot.
        $(document).trigger("localform:view:open", ["preview"]);
        syncCanvas();

        stage.render();
      };

      $toggle.on("click", function () {
        setOpen($preview.prop("hidden"));
      });

      $(document)
        .off("localform:view:open.ffPreview")
        .on("localform:view:open.ffPreview", function (e, view) {
          if (view !== "preview" && isOpen) {
            setOpen(false);
          }
        });

      $(document)
        .off("keydown.ffPreview")
        .on("keydown.ffPreview", function (e) {
          if (e.key === "Escape" && isOpen) {
            setOpen(false);
            $toggle.focus();
          }
        });

      // Leaving the Questions tab takes the preview off screen with it, so it
      // should not still read as open when you come back to a bare canvas.
      $(document)
        .off("localform:tab.ffPreview")
        .on("localform:tab.ffPreview", function (e, target) {
          if (target !== "questions" && isOpen) {
            setOpen(false);
          }
        });
    }

    // -------------------------------------------------------------------
    // The Design tab: a preview that stays beside the controls.
    // -------------------------------------------------------------------

    var $designPreview = $builder.find("#localform-design-preview");

    if ($designPreview.length) {
      var designStage = createStage($designPreview);
      var designOpen = false;

      // Rendered afresh on every visit rather than once. Questions are edited
      // on another tab, and a preview that silently belongs to an older shape
      // of the form is worse than the second it takes to rebuild. Design
      // changes made since do not need it: those are applied to the frame as
      // they are picked, and the rebuild posts them anyway.
      $(document)
        .off("localform:tab.ffDesignPreview")
        .on("localform:tab.ffDesignPreview", function (e, target) {
          designOpen = target === "design";

          if (designOpen) {
            designStage.render();
            return;
          }

          designStage.clear();
        });

      // A colour has settled. The picked colour is already on screen - admin.js
      // put it there as it was dragged - but the border, the quieter text
      // shades and the hover primary are worked out from it on the server, so
      // only a render can show what they became.
      $(document)
        .off("localform:design:settled.ffDesignPreview")
        .on("localform:design:settled.ffDesignPreview", function () {
          if (designOpen) {
            designStage.render();
          }
        });

      $designPreview.on("click", ".localform-preview-refresh", function () {
        designStage.render();
      });
    }
  });
})(jQuery);
