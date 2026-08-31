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
 */
(function ($) {
  "use strict";

  $(function () {
    var $builder = $(".localform-edit-page");
    if (!$builder.length) {
      return;
    }

    var $preview = $builder.find("#localform-preview");
    var $toggle = $builder.find("#localform-preview-btn");
    if (!$preview.length || !$toggle.length) {
      return;
    }

    var $form = $builder.find("form").first();
    var $canvas = $builder.find("#localform-builder-canvas");
    var $frame = $preview.find(".localform-preview-frame");
    var $status = $preview.find(".localform-preview-status");
    var $notices = $preview.find(".localform-preview-notices");
    var config = window.localform_preview || {};
    var strings = config.strings || {};

    var isOpen = false;
    var request = null;

    function say(message) {
      $status.text(message || "").prop("hidden", !message);
    }

    // ---------------------------------------------------------------------
    // Render
    // ---------------------------------------------------------------------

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

          // The frame only counts as ready once the document it was handed has
          // loaded; until then the old preview would be on screen under a
          // status line saying it was building a new one.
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

    function showNotices(notices) {
      if (!notices.length) {
        return;
      }

      notices.forEach(function (notice) {
        $("<p/>", { class: "localform-preview-notice", text: notice }).appendTo(
          $notices,
        );
      });

      $notices.prop("hidden", false);
    }

    // ---------------------------------------------------------------------
    // Toggle
    // ---------------------------------------------------------------------

    // The canvas sits behind whichever full-canvas view is open, and comes
    // back once none is. Derived from what is on screen rather than set by
    // each view in turn: opening one straight from another would otherwise
    // leave the canvas showing through, because the view standing down runs
    // after the view taking over.
    function syncCanvas() {
      $canvas.prop(
        "hidden",
        $builder.find(".localform-canvas-view").not("[hidden]").length > 0,
      );
    }

    function setOpen(open) {
      isOpen = open;
      $preview.prop("hidden", !open);
      $toggle
        .toggleClass("is-active", open)
        .attr("aria-pressed", open ? "true" : "false");

      if (!open) {
        syncCanvas();
        if (request) {
          request.abort();
          request = null;
        }
        // Let go of the rendered document rather than leaving a form - and the
        // public script running inside it - alive behind a hidden panel.
        $frame.removeAttr("srcdoc").prop("hidden", true);
        return;
      }

      // The preview lives in the Questions panel, which has to be the open one
      // for the frame to have a size to lay itself out in.
      $builder
        .find('.localform-builder-tab[data-tab="questions"]')
        .not(".is-active")
        .trigger("click");

      // Tells the other full-canvas views - the diagram, and anything an
      // add-on has added - to stand down, since they share the canvas slot.
      $(document).trigger("localform:view:open", ["preview"]);
      syncCanvas();

      render();
    }

    $toggle.on("click", function () {
      setOpen($preview.prop("hidden"));
    });

    $(document).on("localform:view:open.ffPreview", function (e, view) {
      if (view !== "preview" && isOpen) {
        setOpen(false);
      }
    });

    $(document).on("keydown.ffPreview", function (e) {
      if (e.key === "Escape" && isOpen) {
        setOpen(false);
        $toggle.focus();
      }
    });

    // ---------------------------------------------------------------------
    // Width
    // ---------------------------------------------------------------------

    $preview.on("click", ".localform-preview-width", function () {
      var $button = $(this);

      $preview
        .find(".localform-preview-width")
        .removeClass("is-active")
        .attr("aria-pressed", "false");
      $button.addClass("is-active").attr("aria-pressed", "true");

      $preview
        .find(".localform-preview-stage")
        .attr("data-width", $button.data("width"));
    });
  });
})(jQuery);
