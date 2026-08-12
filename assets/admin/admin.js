(function ($) {
  "use strict";

  $(function () {
    // Scoped to the whole edit page (not just .localform-builder-body) since
    // the top-bar tabs live in a <header> that is a sibling of the body.
    var $builder = $(".localform-edit-page");
    if (!$builder.length) {
      return;
    }

    var $fieldList = $builder.find(".localform-fields-list");
    var fieldTypes = localform_admin.strings.field_types;

    var typeIcons = {
      text: "editor-textcolor",
      email: "email",
      phone: "phone",
      dropdown: "list-view",
      radio: "marker",
      number: "editor-ol",
      checkbox: "yes-alt",
      date: "calendar-alt",
      date_range: "calendar",
      rating: "star-filled",
      textarea: "editor-paragraph",
      text_block: "align-left",
      image_block: "format-image",
      section: "menu-alt",
    };

    function typeHasOptions(type) {
      return type === "dropdown" || type === "checkbox" || type === "radio";
    }

    function typeIcon(type) {
      return (
        '<span class="dashicons dashicons-' +
        (typeIcons[type] || "admin-generic") +
        '"></span>'
      );
    }

    function makeId() {
      return "field_" + Math.random().toString(36).slice(2, 11);
    }

    // Mirrors WordPress sanitize_key(): lowercase a-z0-9 and underscores.
    function slugifyName(label) {
      return label
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, "_")
        .replace(/^_+|_+$/g, "");
    }

    // Mirrors WordPress sanitize_title(): lowercase a-z0-9, dash-separated.
    function slugifyTitle(title) {
      return title
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, "-")
        .replace(/^-+|-+$/g, "");
    }

    function fieldTypeOptions(selectedType) {
      var html = "";
      Object.keys(fieldTypes).forEach(function (type) {
        html +=
          '<option value="' +
          type +
          '"' +
          (type === selectedType ? " selected" : "") +
          ">" +
          escapeHtml(fieldTypes[type]) +
          "</option>";
      });
      return html;
    }

    function renderOptionsField(fieldId, options) {
      var html = '<div class="localform-field-options">';
      html +=
        "<label>" +
        escapeHtml(localform_admin.strings.options || "Options") +
        "</label>";
      html += '<div class="localform-options-list">';
      options.forEach(function (option) {
        html += renderOptionRow(fieldId, option);
      });
      html += "</div>";
      html +=
        '<button type="button" class="button localform-add-option">' +
        escapeHtml(localform_admin.strings.add_option || "Add option") +
        "</button>";
      html += "</div>";
      return html;
    }

    function renderOptionRow(fieldId, value) {
      return (
        '<div class="localform-option-row">' +
        '<input type="text" name="fields[' +
        fieldId +
        '][options][]" value="' +
        escapeHtml(value || "") +
        '" placeholder="' +
        escapeHtml(localform_admin.strings.option || "Option") +
        '">' +
        '<button type="button" class="localform-remove-option"><span class="dashicons dashicons-no-alt"></span></button>' +
        "</div>"
      );
    }

    function renderContentField(fieldId, value) {
      return (
        '<div class="localform-field-row localform-field-row--content">' +
        '<textarea name="fields[' +
        fieldId +
        '][content]" rows="4" placeholder="' +
        escapeHtml(
          localform_admin.strings.content_placeholder ||
            "Write your text here...",
        ) +
        '">' +
        escapeHtml(value || "") +
        "</textarea>" +
        "</div>"
      );
    }

    function renderRangeField(fieldId) {
      return (
        '<div class="localform-field-row localform-field-row--range">' +
        "<label>" +
        escapeHtml(localform_admin.strings.range || "Range") +
        "</label>" +
        '<div class="localform-range-inputs">' +
        '<input type="number" name="fields[' +
        fieldId +
        '][min_value]" value="" placeholder="' +
        escapeHtml(localform_admin.strings.min_value || "Min") +
        '" step="any">' +
        '<span class="localform-range-sep">\u2013</span>' +
        '<input type="number" name="fields[' +
        fieldId +
        '][max_value]" value="" placeholder="' +
        escapeHtml(localform_admin.strings.max_value || "Max") +
        '" step="any">' +
        "</div></div>"
      );
    }

    function renderRatingField(fieldId, min, max, style) {
      return (
        '<div class="localform-field-row localform-field-row--rating">' +
        "<label>" +
        escapeHtml(localform_admin.strings.rating_scale || "Rating scale") +
        "</label>" +
        '<div class="localform-range-inputs">' +
        '<input type="number" name="fields[' +
        fieldId +
        '][rating_min]" value="' +
        escapeHtml(String(min)) +
        '" min="0" max="9" step="1">' +
        '<span class="localform-range-sep">–</span>' +
        '<input type="number" name="fields[' +
        fieldId +
        '][rating_max]" value="' +
        escapeHtml(String(max)) +
        '" min="1" max="10" step="1">' +
        "</div>" +
        '<select name="fields[' +
        fieldId +
        '][rating_style]">' +
        '<option value="numbers"' +
        (style !== "stars" ? " selected" : "") +
        ">" +
        escapeHtml(localform_admin.strings.rating_style_numbers || "Numbers") +
        "</option>" +
        '<option value="stars"' +
        (style === "stars" ? " selected" : "") +
        ">" +
        escapeHtml(localform_admin.strings.rating_style_stars || "Stars") +
        "</option>" +
        "</select>" +
        "</div>"
      );
    }

    function renderDateRangeField(fieldId, bothRequired) {
      return (
        '<div class="localform-field-row localform-field-row--daterange">' +
        '<label class="localform-required-toggle">' +
        '<input type="checkbox" class="localform-switch-input" name="fields[' +
        fieldId +
        '][date_range_both_required]" value="1"' +
        (bothRequired ? " checked" : "") +
        "> <span>" +
        escapeHtml(
          localform_admin.strings.require_both_dates ||
            "Require both start and end date",
        ) +
        "</span></label>" +
        "</div>"
      );
    }

    function renderImageItem(fieldId, attachment) {
      var thumbUrl =
        attachment.sizes && attachment.sizes.thumbnail
          ? attachment.sizes.thumbnail.url
          : attachment.url;
      return (
        '<div class="localform-image-block-item" data-id="' +
        attachment.id +
        '">' +
        '<img src="' +
        escapeHtml(thumbUrl) +
        '" alt="">' +
        '<button type="button" class="localform-image-block-remove" title="' +
        escapeHtml(localform_admin.strings.remove_image || "Remove image") +
        '"><span class="dashicons dashicons-no-alt"></span></button>' +
        '<input type="hidden" name="fields[' +
        fieldId +
        '][images][]" value="' +
        attachment.id +
        '">' +
        "</div>"
      );
    }

    function renderImagesField(fieldId) {
      return (
        '<div class="localform-field-row localform-field-row--images">' +
        '<div class="localform-image-block-preview"></div>' +
        '<button type="button" class="button localform-image-block-select">' +
        escapeHtml(localform_admin.strings.select_images || "Select Images") +
        "</button>" +
        "</div>"
      );
    }

    function addField(type) {
      var id = makeId();
      var label = fieldTypes[type] || type;
      var isTextBlock = type === "text_block";
      var isImageBlock = type === "image_block";
      var isSection = type === "section";
      var isStatic = isTextBlock || isImageBlock || isSection;
      var questionPlaceholder = isSection
        ? localform_admin.strings.section_title || "Section title"
        : isStatic
          ? localform_admin.strings.heading_optional || "Heading (optional)"
          : localform_admin.strings.question || "Question";
      var cardClass =
        "localform-field-card" +
        (isStatic ? " is-static-block" : "") +
        (isTextBlock ? " is-text-block" : "") +
        (isImageBlock ? " is-image-block" : "") +
        (isSection ? " is-section" : "");

      var $card = $(
        '<div class="' +
          cardClass +
          '" data-field-id="' +
          id +
          '">' +
          '<div class="localform-field-card-inner">' +
          '<div class="localform-field-header">' +
          '<div class="localform-field-handle" title="' +
          escapeHtml(
            localform_admin.strings.drag_to_reorder || "Drag to reorder",
          ) +
          '"></div>' +
          "</div>" +
          '<div class="localform-field-body">' +
          '<div class="localform-field-row localform-field-row--question">' +
          '<div class="localform-field-question"><input type="text" name="fields[' +
          id +
          '][label]" value="' +
          escapeHtml(label) +
          '" placeholder="' +
          escapeHtml(questionPlaceholder) +
          '" class="localform-field-label-input"></div>' +
          '<div class="localform-field-type"><select name="fields[' +
          id +
          '][type]" class="localform-field-type-select">' +
          fieldTypeOptions(type) +
          "</select></div>" +
          '<div class="localform-field-actions">' +
          '<div class="localform-field-menu-wrap">' +
          '<button type="button" class="localform-field-menu-toggle" title="' +
          escapeHtml(
            localform_admin.strings.field_settings || "Field settings",
          ) +
          '"><span class="dashicons dashicons-ellipsis"></span></button>' +
          '<div class="localform-field-menu">' +
          '<button type="button" class="localform-field-menu-item localform-toggle-name-visibility">' +
          "<span>" +
          escapeHtml(
            localform_admin.strings.show_field_name || "Show field name",
          ) +
          "</span>" +
          '<span class="dashicons dashicons-yes"></span>' +
          "</button>" +
          '<button type="button" class="localform-field-menu-item localform-duplicate-field">' +
          "<span>" +
          escapeHtml(localform_admin.strings.duplicate || "Duplicate") +
          "</span>" +
          '<span class="dashicons dashicons-admin-page"></span>' +
          "</button>" +
          "</div></div>" +
          '<button type="button" class="localform-remove-field" title="' +
          escapeHtml(
            localform_admin.strings.delete_question || "Delete question",
          ) +
          '"><span class="dashicons dashicons-trash"></span></button>' +
          "</div>" +
          "</div>" +
          '<div class="localform-field-row localform-field-row--name"><input type="text" name="fields[' +
          id +
          '][name]" value="' +
          escapeHtml(slugifyName(label)) +
          '" placeholder="' +
          escapeHtml(
            localform_admin.strings.field_name ||
              "Field name (used in database)",
          ) +
          '" class="localform-field-name-input" required></div>' +
          '<div class="localform-field-row localform-field-row--placeholder"><input type="text" name="fields[' +
          id +
          '][placeholder]" value="" placeholder="' +
          escapeHtml(
            localform_admin.strings.placeholder_text || "Placeholder text",
          ) +
          '"></div>' +
          (isTextBlock || isSection ? renderContentField(id, "") : "") +
          (isImageBlock ? renderImagesField(id) : "") +
          (typeHasOptions(type) ? renderOptionsField(id, []) : "") +
          (type === "number" ? renderRangeField(id) : "") +
          (type === "rating" ? renderRatingField(id, 1, 5, "numbers") : "") +
          (type === "date_range" ? renderDateRangeField(id, true) : "") +
          "</div>" +
          '<div class="localform-field-footer"><label class="localform-required-toggle"><input type="checkbox" class="localform-switch-input" name="fields[' +
          id +
          '][required]" value="1"> <span>' +
          escapeHtml(localform_admin.strings.required || "Required") +
          "</span></label></div>" +
          "</div></div>",
      );

      $fieldList.append($card);
      bindFieldCard($card);
      $fieldList
        .find(".localform-field-card.is-active")
        .not($card)
        .removeClass("is-active");
      $card.addClass("is-active");
      $card.find(".localform-field-label-input").focus();
      $card[0].scrollIntoView({ block: "center", behavior: "smooth" });
    }

    // Replace the native type <select> with an icon-based dropdown.
    // The select stays (hidden) as the source of truth for saving.
    function enhanceTypeSelect($card) {
      var $wrap = $card.find(".localform-field-type");
      var $select = $wrap.find(".localform-field-type-select");
      if (!$select.length || $wrap.hasClass("localform-type-enhanced")) {
        return;
      }
      $wrap.addClass("localform-type-enhanced");

      var $trigger = $(
        '<button type="button" class="localform-type-trigger" aria-haspopup="listbox" aria-expanded="false"></button>',
      );
      var $menu = $('<div class="localform-type-menu" role="listbox"></div>');

      Object.keys(fieldTypes).forEach(function (type) {
        $menu.append(
          '<button type="button" class="localform-type-option" role="option" data-type="' +
            type +
            '">' +
            typeIcon(type) +
            '<span class="localform-type-option-label">' +
            escapeHtml(fieldTypes[type]) +
            "</span>" +
            '<span class="dashicons dashicons-yes localform-type-check"></span>' +
            "</button>",
        );
      });

      function syncTrigger() {
        var type = $select.val();
        $trigger.html(
          typeIcon(type) +
            '<span class="localform-type-trigger-label">' +
            escapeHtml(fieldTypes[type] || type) +
            "</span>" +
            '<span class="dashicons dashicons-arrow-down-alt2 localform-type-caret"></span>',
        );
        $menu.find(".localform-type-option").each(function () {
          $(this).toggleClass("is-selected", $(this).data("type") === type);
        });
      }

      $trigger.on("click", function (e) {
        e.stopPropagation();
        $(".localform-field-menu.is-open").removeClass("is-open");
        $(".localform-type-menu.is-open").not($menu).removeClass("is-open");
        $menu.toggleClass("is-open");
        $trigger.attr(
          "aria-expanded",
          $menu.hasClass("is-open") ? "true" : "false",
        );
      });

      $menu.on("click", ".localform-type-option", function () {
        $select.val($(this).data("type")).trigger("change");
        $menu.removeClass("is-open");
        $trigger.attr("aria-expanded", "false");
      });

      $select.on("change", syncTrigger);
      $wrap.append($trigger).append($menu);
      syncTrigger();
    }

    function bindFieldCard($card) {
      var $labelInput = $card.find(".localform-field-label-input");
      var $nameInput = $card.find(".localform-field-name-input");

      enhanceTypeSelect($card);

      // Auto-fill the field name from the label until the user edits the name manually.
      var nameIsAuto =
        $nameInput.val() === "" ||
        $nameInput.val() === slugifyName($labelInput.val());

      $labelInput.on("input", function () {
        if (nameIsAuto) {
          $nameInput.val(slugifyName($(this).val()));
        }
      });

      $nameInput.on("input", function () {
        nameIsAuto =
          $(this).val() === "" ||
          $(this).val() === slugifyName($labelInput.val());
      });

      // Field settings menu (show/hide the field name row).
      var $menu = $card.find(".localform-field-menu");
      var $nameToggle = $menu.find(".localform-toggle-name-visibility");

      function setNameVisible(visible) {
        $card.toggleClass("localform-show-name", visible);
        $nameToggle.toggleClass("is-active", visible);
      }

      $card.find(".localform-field-menu-toggle").on("click", function (e) {
        e.stopPropagation();
        $(".localform-field-menu.is-open").not($menu).removeClass("is-open");
        $menu.toggleClass("is-open");
      });

      $nameToggle.on("click", function () {
        var visible = !$card.hasClass("localform-show-name");
        setNameVisible(visible);
        $menu.removeClass("is-open");
        if (visible) {
          $nameInput.focus();
        }
      });

      // A hidden required input would block submit invisibly - reveal it instead.
      $nameInput.on("invalid", function () {
        setNameVisible(true);
      });

      $card.find(".localform-remove-field").on("click", function () {
        $card.slideUp(150, function () {
          $card.remove();
        });
      });

      $card.find(".localform-duplicate-field").on("click", function () {
        var oldId = $card.data("field-id");
        var newId = makeId();

        // Deep-clone the card and swap every reference to the old field ID.
        var $clone = $card.clone(false);
        $clone.attr("data-field-id", newId);
        $clone.find("[name]").each(function () {
          $(this).attr(
            "name",
            $(this)
              .attr("name")
              .replace("fields[" + oldId + "]", "fields[" + newId + "]"),
          );
        });
        $clone.find("[value]").each(function () {
          if ($(this).attr("name") && $(this).attr("name").endsWith("[id]")) {
            $(this).val(newId);
          }
        });

        // Give the copy a distinct field name to avoid duplicate-key issues.
        var $cloneNameInput = $clone.find(".localform-field-name-input");
        var baseName = $cloneNameInput.val().replace(/_copy(\d+)?$/, "");
        $cloneNameInput.val(baseName + "_copy");

        $menu.removeClass("is-open");
        $card.after($clone);
        bindFieldCard($clone);
        $clone[0].scrollIntoView({ block: "nearest", behavior: "smooth" });
      });

      $card.find(".localform-field-type-select").on("change", function () {
        var newType = $(this).val();
        var fieldId = $card.data("field-id");
        var $body = $card.find(".localform-field-body");
        var hasOptions = typeHasOptions(newType);
        var isTextBlock = newType === "text_block";
        var isImageBlock = newType === "image_block";
        var isSection = newType === "section";
        var isStatic = isTextBlock || isImageBlock || isSection;
        var isNumber = newType === "number";
        var isRating = newType === "rating";
        var isDateRange = newType === "date_range";
        var $options = $body.find(".localform-field-options");
        var $content = $body.find(".localform-field-row--content");
        var $images = $body.find(".localform-field-row--images");
        var $range = $body.find(".localform-field-row--range");
        var $rating = $body.find(".localform-field-row--rating");
        var $daterange = $body.find(".localform-field-row--daterange");

        $card.toggleClass("is-static-block", isStatic);
        $card.toggleClass("is-text-block", isTextBlock);
        $card.toggleClass("is-image-block", isImageBlock);
        $card.toggleClass("is-section", isSection);
        $labelInput.attr(
          "placeholder",
          isSection
            ? localform_admin.strings.section_title || "Section title"
            : isStatic
              ? localform_admin.strings.heading_optional || "Heading (optional)"
              : localform_admin.strings.question || "Question",
        );

        if (hasOptions && !$options.length) {
          $body.append(renderOptionsField(fieldId, []));
          bindOptions($body.find(".localform-field-options"));
        } else if (!hasOptions && $options.length) {
          $options.remove();
        }

        if ((isTextBlock || isSection) && !$content.length) {
          $body.append(renderContentField(fieldId, ""));
        } else if (!isTextBlock && !isSection && $content.length) {
          $content.remove();
        }

        if (isImageBlock && !$images.length) {
          $body.append(renderImagesField(fieldId));
          bindImageBlock($body.find(".localform-field-row--images"));
        } else if (!isImageBlock && $images.length) {
          $images.remove();
        }

        if (isNumber && !$range.length) {
          $body.append(renderRangeField(fieldId));
        } else if (!isNumber && $range.length) {
          $range.remove();
        }

        if (isRating && !$rating.length) {
          $body.append(renderRatingField(fieldId, 1, 5, "numbers"));
        } else if (!isRating && $rating.length) {
          $rating.remove();
        }

        if (isDateRange && !$daterange.length) {
          $body.append(renderDateRangeField(fieldId, true));
        } else if (!isDateRange && $daterange.length) {
          $daterange.remove();
        }
      });

      bindOptions($card.find(".localform-field-options"));
      bindImageBlock($card.find(".localform-field-row--images"));
    }

    function bindImageBlock($imagesRow) {
      if (!$imagesRow.length) {
        return;
      }

      var $preview = $imagesRow.find(".localform-image-block-preview");
      var fieldId = $imagesRow.closest(".localform-field-card").data("field-id");

      function bindRemove($item) {
        $item
          .find(".localform-image-block-remove")
          .off("click")
          .on("click", function () {
            $item.remove();
          });
      }

      $preview.find(".localform-image-block-item").each(function () {
        bindRemove($(this));
      });

      $imagesRow
        .find(".localform-image-block-select")
        .off("click")
        .on("click", function (e) {
          e.preventDefault();

          if (typeof wp === "undefined" || !wp.media) {
            return;
          }

          var frame = wp.media({
            title: localform_admin.strings.select_images || "Select Images",
            multiple: true,
            library: { type: "image" },
          });

          frame.on("select", function () {
            frame
              .state()
              .get("selection")
              .each(function (attachment) {
                var $item = $(renderImageItem(fieldId, attachment.toJSON()));
                bindRemove($item);
                $preview.append($item);
              });
          });

          frame.open();
        });
    }

    function bindOptions($options) {
      if (!$options.length) {
        return;
      }

      $options
        .find(".localform-add-option")
        .off("click")
        .on("click", function () {
          var fieldId = $options
            .closest(".localform-field-card")
            .data("field-id");
          var $row = $(renderOptionRow(fieldId, ""));
          $options.find(".localform-options-list").append($row);
          bindOptionRow($row);
          $row.find("input").focus();
        });

      $options.find(".localform-option-row").each(function () {
        bindOptionRow($(this));
      });
    }

    function bindOptionRow($row) {
      $row
        .find(".localform-remove-option")
        .off("click")
        .on("click", function () {
          $row.remove();
        });
    }

    function escapeHtml(text) {
      var div = document.createElement("div");
      div.textContent = text;
      return div.innerHTML;
    }

    $(document).on("click", function () {
      $(".localform-field-menu.is-open").removeClass("is-open");
      $(".localform-type-menu.is-open").removeClass("is-open");
      $('.localform-type-trigger[aria-expanded="true"]').attr(
        "aria-expanded",
        "false",
      );
    });

    $builder.find(".localform-add-question-btn").on("click", function () {
      addField("text");
    });

    // Floating toolbar (Google Forms-style): add-question, title/description
    // block, image block. Disabled buttons (e.g. sections) are native
    // <button disabled> and never fire click.
    $builder
      .find(".localform-floating-btn[data-add-type]")
      .on("click", function () {
        addField($(this).data("add-type"));
      });

    // Keep the floating toolbar in view while scrolling.
    var $floatingToolbar = $builder.find(".localform-floating-toolbar");
    var $canvasInner = $builder.find(".localform-builder-canvas-inner");
    if ($floatingToolbar.length && $canvasInner.length) {
      var adminBarHeight = $("#wpadminbar").outerHeight() || 32;
      var topBarHeight = $builder.find(".localform-top-bar").outerHeight() || 64;
      var stickyOffset = adminBarHeight + topBarHeight + 20;

      function positionFloatingToolbar() {
        var scrollTop = $(window).scrollTop();
        var canvasTop = $canvasInner.offset().top;
        var relativeScroll = scrollTop + stickyOffset - canvasTop;
        $floatingToolbar.css("top", Math.max(20, relativeScroll) + "px");
      }

      $(window).on(
        "scroll.ffToolbar resize.ffToolbar",
        positionFloatingToolbar,
      );
      positionFloatingToolbar();
    }

    // Top-bar tabs: Questions / Settings toggle which tabpanel is shown.
    // Responses is a plain link to the standalone Responses admin page.
    var $tabs = $builder.find(".localform-builder-tab[data-tab]");
    var $tabpanels = $builder.find(".localform-builder-tabpanel");
    $tabs.on("click", function () {
      var target = $(this).data("tab");
      $tabs.removeClass("is-active").attr("aria-selected", "false");
      $(this).addClass("is-active").attr("aria-selected", "true");
      $tabpanels.each(function () {
        var $panel = $(this);
        $panel.prop("hidden", $panel.data("tabpanel") !== target);
      });
      if (target === "settings") {
        buildSettingsNav();
      }
    });

    // Settings sidebar nav - built lazily the first time the Settings tab
    // is opened so that any Pro-added cards are already in the DOM.
    var settingsNavBuilt = false;
    function buildSettingsNav() {
      if (settingsNavBuilt) {
        return;
      }
      settingsNavBuilt = true;

      var $settingsArea = $builder.find(
        '[data-tabpanel="settings"] .localform-builder-settings',
      );
      var $inner = $settingsArea.find(".localform-builder-settings-inner");
      if (!$inner.length) {
        return;
      }

      var sectionIcons = {
        "localform-section-general": "admin-settings",
        "localform-section-event": "calendar-alt",
        "localform-section-limits": "chart-bar",
        "localform-section-notifications": "email-alt",
        "localform-section-custom-fields": "rest-api",
      };

      var sections = [];
      $inner.find("> .localform-settings-card").each(function (i) {
        var $card = $(this);
        var $h3 = $card.find("> h3").first();
        if (!$h3.length) {
          return;
        }

        var id = $card.attr("id") || "localform-section-auto-" + i;
        $card.attr("id", id);

        sections.push({
          id: id,
          label: $h3.text().trim(),
          icon: sectionIcons[id] || "admin-generic",
        });
      });

      if (sections.length < 3) {
        return;
      }

      // Build the sticky nav.
      var $nav = $(
        '<nav class="localform-settings-nav" aria-label="' +
          escapeHtml("Settings sections") +
          '"></nav>',
      );
      sections.forEach(function (s) {
        var $item = $(
          '<button type="button" class="localform-settings-nav-item">' +
            '<span class="dashicons dashicons-' +
            s.icon +
            '"></span>' +
            '<span class="localform-settings-nav-label">' +
            escapeHtml(s.label) +
            "</span>" +
            "</button>",
        );
        $item.on("click", function () {
          var $target = $("#" + s.id);
          if (!$target.length) {
            return;
          }
          var top = $target.offset().top - 96 - 16;
          $("html, body").animate({ scrollTop: Math.max(0, top) }, 220);
        });
        $nav.append($item);
      });

      // Wrap nav + settings inner in a two-column grid wrapper.
      var $wrapper = $('<div class="localform-settings-nav-wrapper"></div>');
      $inner.before($wrapper);
      $wrapper.append($nav).append($inner);

      // Scroll-spy: highlight the nav item whose section is nearest the top.
      function updateNav() {
        var scrollTop = $(window).scrollTop() + 120;
        var activeId = sections[0].id;
        sections.forEach(function (s) {
          var $el = $("#" + s.id);
          if ($el.length && $el.offset().top <= scrollTop) {
            activeId = s.id;
          }
        });
        $nav.find(".localform-settings-nav-item").each(function (i) {
          $(this).toggleClass(
            "is-active",
            sections[i] && sections[i].id === activeId,
          );
        });
      }

      $(window).on("scroll.settings-nav resize.settings-nav", updateNav);
      updateNav();
    }

    // Question cards only show their toolbar (drag handle, delete, required
    // toggle) while active - mirrors Google Forms' focused-question state.
    $fieldList.on("mousedown", ".localform-field-card", function () {
      $fieldList
        .find(".localform-field-card.is-active")
        .not(this)
        .removeClass("is-active");
      $(this).addClass("is-active");
    });

    $(document).on("mousedown", function (e) {
      if (!$(e.target).closest(".localform-field-card").length) {
        $fieldList
          .find(".localform-field-card.is-active")
          .removeClass("is-active");
      }
    });

    $fieldList.sortable({
      handle: ".localform-field-handle",
      placeholder: "localform-field-placeholder",
      axis: "y",
      opacity: 0.8,
    });

    $fieldList.find(".localform-field-card").each(function () {
      bindFieldCard($(this));
    });

    // Sync top-bar title input with title card input.
    var $titleMirror = $(".localform-title-mirror");
    var $titleCard = $("#localform_title_card");
    var $slugInput = $("#localform_slug");

    // Auto-fill the page slug from the title until the user edits the slug manually.
    var slugIsAuto =
      !$slugInput.length ||
      $slugInput.val() === "" ||
      $slugInput.val() === slugifyTitle($titleCard.val() || "");

    function onTitleInput(value) {
      if (slugIsAuto && $slugInput.length) {
        $slugInput.val(slugifyTitle(value));
      }
    }

    if ($slugInput.length) {
      $slugInput.on("input", function () {
        slugIsAuto =
          $(this).val() === "" ||
          $(this).val() === slugifyTitle($titleCard.val() || "");
      });
    }

    if ($titleMirror.length && $titleCard.length) {
      $titleMirror.on("input", function () {
        $titleCard.val($(this).val());
        onTitleInput($(this).val());
      });
      $titleCard.on("input", function () {
        $titleMirror.val($(this).val());
        onTitleInput($(this).val());
      });
    }

    // Design panel toggle (palette icon in top bar).
    var $designBtn = $builder.find("#localform-design-btn");
    var $designPanel = $builder.find("#localform-design-panel");

    $designBtn.on("click", function (e) {
      e.stopPropagation();
      var opening = $designPanel.prop("hidden");
      $designPanel.prop("hidden", !opening);
      $designBtn.toggleClass("is-active", opening);
    });

    $(document).on("click.ffDesign", function (e) {
      if (
        !$designPanel.prop("hidden") &&
        !$(e.target).closest("#localform-design-panel, #localform-design-btn")
          .length
      ) {
        $designPanel.prop("hidden", true);
        $designBtn.removeClass("is-active");
      }
    });

    $(document).on("keydown.ffDesign", function (e) {
      if (e.key === "Escape" && !$designPanel.prop("hidden")) {
        $designPanel.prop("hidden", true);
        $designBtn.removeClass("is-active");
        $designBtn.focus();
      }
    });

    // Background image picker in design panel.
    var $bgInput = $builder.find("#localform_background_image");
    var $bgPreview = $builder.find(".localform-design-bg-preview");
    var $bgRemove = $builder.find(".localform-remove-bg-image");

    $builder.find(".localform-select-bg-image").on("click", function (e) {
      e.preventDefault();
      if (typeof wp === "undefined" || !wp.media) {
        return;
      }
      var frame = wp.media({
        title:
          localform_admin.strings.select_background || "Select Background Image",
        multiple: false,
        library: { type: "image" },
      });
      frame.on("select", function () {
        var attachment = frame.state().get("selection").first().toJSON();
        var url = attachment.url;
        $bgInput.val(url);
        $bgPreview.find("img").attr("src", url);
        $bgPreview.show();
        $bgRemove.show();
        $canvas[0].style.backgroundImage = "url(" + url + ")";
        $canvas[0].style.backgroundSize = "cover";
        $canvas[0].style.backgroundPosition = "center";
      });
      frame.open();
    });

    $bgRemove.on("click", function () {
      $bgInput.val("");
      $bgPreview.hide().find("img").attr("src", "");
      $bgRemove.hide();
      $canvas[0].style.backgroundImage = "";
      $canvas[0].style.backgroundSize = "";
      $canvas[0].style.backgroundPosition = "";
    });

    // Live-preview: sync form color settings to the canvas CSS variables.
    var $canvas = $("#localform-builder-canvas");
    var colorMap = {
      "style_settings[primary_color]": "--lf-primary",
      "style_settings[background_color]": "--lf-bg",
      "style_settings[card_color]": "--lf-surface",
      "style_settings[text_color]": "--lf-text",
    };
    $.each(colorMap, function (inputName, cssVar) {
      $builder
        .find('input[name="' + inputName + '"]')
        .on("input change", function () {
          $canvas[0].style.setProperty(cssVar, $(this).val());
        });
    });

    // Live-preview: show/hide canvas logo when the toggle changes.
    $builder.find("#localform_show_logo").on("change", function () {
      $canvas.find(".localform-canvas-logo").toggle(this.checked);
    });

    // Live-preview: show/hide canvas footer when the toggle changes.
    $builder.find("#localform_show_footer").on("change", function () {
      $canvas.find(".localform-canvas-footer").toggle(this.checked);
    });

    // Live-preview: sync font family to the canvas CSS variable. Both the
    // stacks and the stylesheet URLs come from PHP (LocalForm\Fonts); the
    // stylesheets are bundled with the plugin, so switching fonts in the
    // builder never requests anything from a third party.
    var fonts = (window.localform_admin && window.localform_admin.fonts) || {};

    $builder.find("#localform_font_family").on("change", function () {
      var font = fonts[$(this).val()];
      if (!font) {
        return;
      }

      $canvas[0].style.setProperty("--lf-font", font.stack);

      if (font.css_url && !$('link[href="' + font.css_url + '"]').length) {
        $('<link rel="stylesheet">').attr("href", font.css_url).appendTo("head");
      }
    });

    // Live-preview: sync font size to the canvas class.
    $builder.find("#localform_font_size").on("change", function () {
      var size = $(this).val();
      $canvas.removeClass("localform-font-sm localform-font-lg");
      if (size !== "md") {
        $canvas.addClass("localform-font-" + size);
      }
    });

    // Status toggle in the top bar.
    var $statusInput = $builder.find("#localform_status_input");
    var $statusToggle = $builder.find("#localform-status-toggle");

    $statusToggle.on("click", function () {
      var current = $statusInput.val();
      var next = current === "publish" ? "draft" : "publish";
      $statusInput.val(next);
      $statusToggle
        .removeClass(
          "localform-status-toggle--publish localform-status-toggle--draft",
        )
        .addClass("localform-status-toggle--" + next);
      $statusToggle
        .find(".localform-status-toggle-label")
        .text(
          next === "publish"
            ? localform_admin.strings.published || "Published"
            : localform_admin.strings.draft || "Draft",
        );
    });

    // Share panel: the form's link, its QR code and the embed shortcode.
    var $shareBtn = $builder.find("#localform-share-btn");
    var $sharePanel = $builder.find("#localform-share-panel");

    $shareBtn.on("click", function (e) {
      e.stopPropagation();
      var opening = $sharePanel.prop("hidden");
      $sharePanel.prop("hidden", !opening);
      $shareBtn.toggleClass("is-active", opening).attr("aria-expanded", opening);
    });

    function closeSharePanel() {
      $sharePanel.prop("hidden", true);
      $shareBtn.removeClass("is-active").attr("aria-expanded", "false");
    }

    $(document).on("click.ffShare", function (e) {
      if (
        !$sharePanel.prop("hidden") &&
        !$(e.target).closest("#localform-share-panel, #localform-share-btn")
          .length
      ) {
        closeSharePanel();
      }
    });

    $(document).on("keydown.ffShare", function (e) {
      if (e.key === "Escape" && !$sharePanel.prop("hidden")) {
        closeSharePanel();
        $shareBtn.focus();
      }
    });

    // The panel lives inside the builder's <form>, where Enter in a text field
    // would submit and save the form - not what someone selecting a link to
    // copy expects.
    $sharePanel.on("keydown", ".localform-share-field", function (e) {
      if (e.key === "Enter") {
        e.preventDefault();
      }
    });

    // Selecting the whole value on focus makes the manual copy route (for
    // anyone who prefers the keyboard) a single Ctrl+C.
    $sharePanel.on("focus", ".localform-share-field", function () {
      this.select();
    });

    function copyText(text) {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        return navigator.clipboard.writeText(text);
      }

      // Fallback for older browsers and for non-secure origins, where the
      // clipboard API is unavailable.
      var $tmp = $('<textarea style="position:fixed;opacity:0">')
        .val(text)
        .appendTo("body");
      $tmp[0].select();
      document.execCommand("copy");
      $tmp.remove();
      return $.Deferred().resolve().promise();
    }

    $sharePanel.on("click", ".localform-share-copy", function () {
      var $btn = $(this);
      // attr() rather than data(): jQuery's data() tries to coerce values, and
      // the embed snippet starts with '[' - it must stay the literal string.
      var text = $btn.attr("data-copy");
      if (!text) return;

      var original = $btn.text();
      $.when(copyText(text)).done(function () {
        $btn.text(localform_admin.strings.copied || "Copied!");
        setTimeout(function () {
          $btn.text(original);
        }, 2000);
      });
    });

    // Download the QR code that is already on the page, rather than asking the
    // server for it again - the SVG in the panel is the artefact.
    $sharePanel.on("click", ".localform-share-qr-download", function () {
      var svg = $sharePanel.find("#localform-share-qr svg")[0];
      if (!svg) return;

      var blob = new Blob([svg.outerHTML], { type: "image/svg+xml" });
      var url = URL.createObjectURL(blob);
      var link = document.createElement("a");

      link.href = url;
      link.download = $(this).attr("data-filename") || "qr-code.svg";
      document.body.appendChild(link);
      link.click();
      document.body.removeChild(link);
      URL.revokeObjectURL(url);
    });

    // Custom fields (webhook metadata) add/remove.
    var $customFieldsList = $builder.find(".localform-custom-fields-list");
    if ($customFieldsList.length) {
      function bindCustomFieldRow($row) {
        $row.find(".localform-remove-custom-field").on("click", function () {
          $row.remove();
        });
      }

      $customFieldsList.find(".localform-custom-field-row").each(function () {
        bindCustomFieldRow($(this));
      });

      $builder.find(".localform-add-custom-field").on("click", function () {
        var $row = $(
          '<div class="localform-custom-field-row">' +
            '<input type="text" name="custom_fields[key][]" value="" placeholder="' +
            escapeHtml(localform_admin.strings.key || "Key") +
            '">' +
            '<input type="text" name="custom_fields[value][]" value="" placeholder="' +
            escapeHtml(localform_admin.strings.value || "Value") +
            '">' +
            '<button type="button" class="button localform-remove-custom-field"><span class="dashicons dashicons-no-alt"></span></button>' +
            "</div>",
        );
        $customFieldsList.append($row);
        bindCustomFieldRow($row);
        $row.find("input").first().focus();
      });
    }

    // Tags: pill/chip input backed by hidden tags[] inputs.
    var $tagsField = $builder.find(".localform-tags-field");
    if ($tagsField.length) {
      var $tagsList = $tagsField.find(".localform-tags-list");
      var $tagsInput = $tagsField.find(".localform-tags-input");

      function bindTagRemove($pill) {
        $pill.find(".localform-tag-remove").on("click", function () {
          $pill.remove();
        });
      }

      function tagExists(tag) {
        var exists = false;
        $tagsList.find(".localform-tag-pill input").each(function () {
          if ($(this).val().toLowerCase() === tag.toLowerCase()) {
            exists = true;
          }
        });
        return exists;
      }

      function addTag(tag) {
        tag = tag.trim();
        if (!tag || tagExists(tag)) {
          return;
        }
        var $pill = $(
          '<span class="localform-tag-pill">' +
            escapeHtml(tag) +
            '<button type="button" class="localform-tag-remove" aria-label="' +
            escapeHtml(localform_admin.strings.remove_tag || "Remove tag") +
            '">&times;</button>' +
            '<input type="hidden" name="tags[]" value="' +
            escapeHtml(tag) +
            '">' +
            "</span>",
        );
        bindTagRemove($pill);
        $tagsList.append($pill);
      }

      $tagsList.find(".localform-tag-pill").each(function () {
        bindTagRemove($(this));
      });

      $tagsInput.on("keydown", function (e) {
        if (e.key === "Enter" || e.key === ",") {
          e.preventDefault();
          addTag($(this).val().replace(/,$/, ""));
          $(this).val("");
        } else if (e.key === "Backspace" && $(this).val() === "") {
          $tagsList.find(".localform-tag-pill").last().remove();
        }
      });

      $tagsInput.on("blur", function () {
        if ($(this).val().trim()) {
          addTag($(this).val());
          $(this).val("");
        }
      });
    }
  });
})(jQuery);
