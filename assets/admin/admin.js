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
      consent: "privacy",
      date: "calendar-alt",
      date_range: "calendar",
      rating: "star-filled",
      likert: "editor-table",
      grid: "grid-view",
      checkbox_grid: "grid-view",
      ranking: "sort",
      allocation: "chart-pie",
      slider: "leftright",
      textarea: "editor-paragraph",
      text_block: "align-left",
      image_block: "format-image",
      section: "menu-alt",
    };

    function typeHasOptions(type) {
      return (
        type === "dropdown" ||
        type === "checkbox" ||
        type === "radio" ||
        // A grid's columns are its options, edited in the same list.
        typeHasMatrixColumns(type)
      );
    }

    // Every field type built on a matrix: statements down the side, one shared
    // set of answers across the top.
    function typeIsMatrix(type) {
      return (
        type === "likert" ||
        type === "grid" ||
        type === "checkbox_grid" ||
        // A ranking's columns are the places, a constant sum's answers are
        // typed in - neither is edited, but both are lists of statements.
        type === "ranking" ||
        type === "allocation"
      );
    }

    // Matrix types whose columns are not edited by hand.
    function typeHasMatrixColumns(type) {
      return type === "grid" || type === "checkbox_grid";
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
      options.forEach(function (option, index) {
        html += renderOptionRow(fieldId, option, index, false);
      });
      html += "</div>";
      html +=
        '<button type="button" class="button localform-add-option">' +
        escapeHtml(localform_admin.strings.add_option || "Add option") +
        "</button>";
      html += "</div>";
      return html;
    }

    function renderOptionRow(fieldId, value, index, isCorrect) {
      var correctLabel = escapeHtml(
        localform_admin.strings.correct_answer || "Correct answer",
      );

      return (
        '<div class="localform-option-row">' +
        '<input type="text" name="fields[' +
        fieldId +
        '][options][]" value="' +
        escapeHtml(value || "") +
        '" placeholder="' +
        escapeHtml(localform_admin.strings.option || "Option") +
        '">' +
        // The answer key travels by option index, not by option text, so
        // renaming an option in the same save that marks it correct still
        // lands on the right one. renumberOptions() keeps them in step.
        '<label class="localform-option-correct" title="' +
        correctLabel +
        '"><input type="checkbox" name="fields[' +
        fieldId +
        '][quiz_correct][]" value="' +
        (index || 0) +
        '"' +
        (isCorrect ? " checked" : "") +
        '><span class="dashicons dashicons-yes"></span>' +
        '<span class="screen-reader-text">' +
        correctLabel +
        "</span></label>" +
        '<button type="button" class="localform-remove-option"><span class="dashicons dashicons-no-alt"></span></button>' +
        "</div>"
      );
    }

    // Option indices are positional, so any add, remove or reorder has to
    // renumber the whole list or the answer key drifts onto the wrong option.
    function renumberOptions($options) {
      $options.find(".localform-option-row").each(function (index) {
        $(this)
          .find('.localform-option-correct input[type="checkbox"]')
          .val(String(index));
      });
    }

    function typeIsGradable(type) {
      var gradable = localform_admin.strings.quiz_gradable_types || [];
      return gradable.indexOf(type) !== -1;
    }

    function quizHint(type) {
      if (type === "checkbox") {
        return localform_admin.strings.quiz_hint_checkbox || "";
      }
      if (type === "radio" || type === "dropdown") {
        return localform_admin.strings.quiz_hint_radio || "";
      }
      if (type === "number") {
        return localform_admin.strings.quiz_hint_number || "";
      }
      return localform_admin.strings.quiz_hint_text || "";
    }

    // Mirrors Admin::render_admin_field_quiz(). Rendered for every gradable
    // question whatever quiz mode is set to; the page-level is-quiz-mode class
    // decides whether it is on screen.
    function renderQuizField(fieldId, type, answers, points, feedback) {
      var isChoice =
        type === "radio" || type === "dropdown" || type === "checkbox";

      var html =
        '<div class="localform-field-row localform-field-row--quiz">' +
        "<label>" +
        escapeHtml(localform_admin.strings.answer_key || "Answer key") +
        "</label>";

      if (isChoice) {
        html += '<p class="description">' + escapeHtml(quizHint(type)) + "</p>";
      } else {
        html +=
          '<textarea name="fields[' +
          fieldId +
          '][quiz_answers_text]" rows="2" placeholder="' +
          escapeHtml(
            localform_admin.strings.quiz_accepted ||
              "Accepted answers, one per line",
          ) +
          '">' +
          escapeHtml((answers || []).join("\n")) +
          "</textarea>" +
          '<p class="description">' +
          escapeHtml(quizHint(type)) +
          "</p>";
      }

      html +=
        '<div class="localform-quiz-field-meta">' +
        '<label class="localform-quiz-points"><span>' +
        escapeHtml(localform_admin.strings.quiz_points || "Points") +
        '</span><input type="number" name="fields[' +
        fieldId +
        '][quiz_points]" value="' +
        escapeHtml(String(points === undefined ? 1 : points)) +
        '" min="0" max="1000" step="0.5"></label>' +
        '<input type="text" class="localform-quiz-feedback" name="fields[' +
        fieldId +
        '][quiz_feedback]" value="' +
        escapeHtml(feedback || "") +
        '" placeholder="' +
        escapeHtml(
          localform_admin.strings.quiz_feedback ||
            "Explanation shown with the result (optional)",
        ) +
        '">' +
        "</div>" +
        "</div>";

      return html;
    }

    function renderContentField(fieldId, value, placeholder) {
      return (
        '<div class="localform-field-row localform-field-row--content">' +
        '<textarea name="fields[' +
        fieldId +
        // richtext.js picks this up on its own once the row is in the DOM.
        '][content]" data-richtext="1" rows="4" placeholder="' +
        escapeHtml(
          placeholder ||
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
      var step = escapeHtml(localform_admin.strings.number_step || "Step");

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
        '<input type="number" name="fields[' +
        fieldId +
        '][number_step]" value="" min="0" step="any" aria-label="' +
        step +
        '" placeholder="' +
        step +
        '">' +
        "</div></div>"
      );
    }

    // A per-field cap on how much can be typed in. Left empty the field uses
    // the default for its type, which is what almost every field should do -
    // this is here for the one answer that has to be short, or the one that
    // has to be much longer than usual.
    //
    // Lives in the card's footer beside Required, so it is only on screen for
    // the question being worked on. Must stay identical to the PHP renderer,
    // or a question would change shape the moment its type was switched.
    function renderMaxLengthControl(fieldId, value) {
      return (
        '<label class="localform-maxlength-control" title="' +
        escapeHtml(
          localform_admin.strings.max_length_help ||
            "Characters. Leave empty for the default for this field type.",
        ) +
        '"><span>' +
        escapeHtml(localform_admin.strings.max_length || "Maximum length") +
        "</span>" +
        '<input type="number" name="fields[' +
        fieldId +
        '][max_length]" value="' +
        escapeHtml(value ? String(value) : "") +
        '" min="1" step="1" placeholder="' +
        escapeHtml(localform_admin.strings.max_length_default || "Default") +
        '"></label>'
      );
    }

    function typeHasMaxLength(type) {
      return (
        type === "text" ||
        type === "textarea" ||
        type === "email" ||
        type === "phone"
      );
    }

    function renderRatingField(fieldId, min, max, style) {
      return (
        '<div class="localform-field-row localform-field-row--rating' +
        (style === "nps" ? " is-nps" : "") +
        '">' +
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
        '][rating_style]" aria-label="' +
        escapeHtml(localform_admin.strings.rating_style || "Rating style") +
        '">' +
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
        '<option value="nps"' +
        (style === "nps" ? " selected" : "") +
        ">" +
        escapeHtml(
          localform_admin.strings.rating_style_nps || "Net Promoter Score",
        ) +
        "</option>" +
        "</select>" +
        // Filled in by bindRating(): the scale as it will be answered.
        '<div class="localform-rating-preview" aria-hidden="true"></div>' +
        "</div>"
      );
    }

    // One statement of a Likert grid. The hidden id travels with the wording:
    // answers are stored against it, so a statement can be reworded without
    // the answers already collected losing track of which one they belong to.
    // A row added here posts an empty id and is given one when the form saves.
    //
    // The answer cells beside it are not here: they are drawn by
    // decorateMatrix(), because how many there are follows from the scale.
    function renderMatrixRow(fieldId, id, label, type) {
      var listsItems = type === "ranking" || type === "allocation";

      return (
        '<div class="localform-option-row localform-matrix-row">' +
        '<input type="hidden" name="fields[' +
        fieldId +
        '][matrix_rows][id][]" value="' +
        escapeHtml(id || "") +
        '">' +
        '<input type="text" name="fields[' +
        fieldId +
        '][matrix_rows][label][]" value="' +
        escapeHtml(label || "") +
        '" placeholder="' +
        escapeHtml(
          listsItems
            ? localform_admin.strings.matrix_item || "Item"
            : localform_admin.strings.likert_statement || "Statement",
        ) +
        '">' +
        '<button type="button" class="localform-remove-matrix-row"><span class="dashicons dashicons-no-alt"></span></button>' +
        "</div>"
      );
    }

    // Mirrors Admin::render_admin_field_matrix(). Only the inputs are built
    // here; decorateMatrix() draws the grid around them.
    function renderMatrixField(fieldId, type) {
      // A ranking puts items in order and a constant sum shares a total out
      // between them; "statement" is the wrong word for either.
      var listsItems = type === "ranking" || type === "allocation";
      var scales = localform_admin.strings.likert_scales || {};
      var widths = localform_admin.strings.likert_widths || [3, 4, 5, 7];
      var scaleOptions = "";
      var widthOptions = "";
      var rows = "";
      var i;

      Object.keys(scales).forEach(function (slug) {
        scaleOptions +=
          '<option value="' +
          escapeHtml(slug) +
          '">' +
          escapeHtml(scales[slug]) +
          "</option>";
      });
      scaleOptions +=
        '<option value="custom">' +
        escapeHtml(localform_admin.strings.likert_custom || "Custom") +
        "</option>";

      widths.forEach(function (width) {
        widthOptions +=
          '<option value="' +
          escapeHtml(String(width)) +
          '"' +
          (Number(width) === 5 ? " selected" : "") +
          ">" +
          escapeHtml(
            (localform_admin.strings.likert_points || "%d points").replace(
              "%d",
              String(width),
            ),
          ) +
          "</option>";
      });

      // Three empty statements to type into, rather than an empty list and a
      // button to press first.
      for (i = 0; i < 3; i++) {
        rows += renderMatrixRow(fieldId, "", "", type);
      }

      // A Likert is answered on a scale, so it carries the scale controls; a
      // grid's columns are its options, edited in the options list above.
      var scale =
        type !== "likert"
          ? ""
          : '<div class="localform-field-row localform-field-row--likert-scale">' +
            "<label>" +
            escapeHtml(localform_admin.strings.likert_scale || "Scale") +
            "</label>" +
            '<select name="fields[' +
            fieldId +
            '][likert_scale]" class="localform-likert-scale-select">' +
            scaleOptions +
            "</select>" +
            '<select name="fields[' +
            fieldId +
            '][likert_points]" class="localform-likert-points-select" aria-label="' +
            escapeHtml(
              localform_admin.strings.likert_points_label ||
                "Points on the scale",
            ) +
            '">' +
            widthOptions +
            "</select>" +
            "</div>";

      // Where a custom scale's labels live while a preset is selected, so that
      // picking a preset does not throw away a scale that was typed out.
      var custom =
        type !== "likert"
          ? ""
          : '<div class="localform-likert-custom-store" hidden></div>' +
            '<label class="localform-required-toggle">' +
            '<input type="checkbox" class="localform-switch-input localform-likert-na-input" name="fields[' +
            fieldId +
            '][likert_na]" value="1"> <span>' +
            escapeHtml(
              localform_admin.strings.likert_na ||
                'Offer a "Not applicable" column',
            ) +
            "</span></label>";

      return (
        '<div class="localform-field-matrix" data-matrix-type="' +
        escapeHtml(type) +
        '">' +
        "<label>" +
        escapeHtml(
          listsItems
            ? localform_admin.strings.matrix_items || "Items"
            : localform_admin.strings.likert_statements || "Statements",
        ) +
        "</label>" +
        scale +
        '<div class="localform-matrix-grid">' +
        '<div class="localform-matrix-head"></div>' +
        '<div class="localform-matrix-rows">' +
        rows +
        "</div>" +
        "</div>" +
        '<button type="button" class="button localform-add-matrix-row">' +
        escapeHtml(
          listsItems
            ? localform_admin.strings.matrix_add_item || "Add item"
            : localform_admin.strings.likert_add_statement || "Add statement",
        ) +
        "</button>" +
        // Shown while the question has nothing to answer: the form leaves such
        // a question off, and finding that out from the published form is no
        // way to find it out.
        '<p class="localform-matrix-empty-note">' +
        escapeHtml(
          listsItems
            ? localform_admin.strings.matrix_no_items ||
                "Add an item, or this question is left off the form."
            : localform_admin.strings.matrix_no_statements ||
                "Add a statement, or this question is left off the form.",
        ) +
        "</p>" +
        custom +
        '<label class="localform-required-toggle">' +
        // Defaults to on, so the box posts a 0 when it is unticked: an
        // unticked checkbox posts nothing, and a field definition that does
        // not mention the key means "use the default", which is on.
        '<input type="hidden" name="fields[' +
        fieldId +
        '][matrix_require_all]" value="0">' +
        '<input type="checkbox" class="localform-switch-input" name="fields[' +
        fieldId +
        '][matrix_require_all]" value="1" checked> <span>' +
        escapeHtml(
          listsItems
            ? localform_admin.strings.matrix_require_all_items ||
                "Require an answer to every item"
            : localform_admin.strings.matrix_require_all ||
                "Require an answer to every statement",
        ) +
        "</span></label>" +
        "</div>"
      );
    }

    function renderAllocationField(fieldId) {
      return (
        '<div class="localform-field-row localform-field-row--allocation">' +
        "<label>" +
        escapeHtml(
          localform_admin.strings.allocation_total || "Total to share out",
        ) +
        "</label>" +
        '<input type="number" class="localform-allocation-total" name="fields[' +
        fieldId +
        '][allocation_total]" value="100" min="1" step="1">' +
        '<input type="text" class="localform-allocation-unit" name="fields[' +
        fieldId +
        '][allocation_unit]" value="" placeholder="' +
        escapeHtml(
          localform_admin.strings.allocation_unit || "Unit (optional)",
        ) +
        '">' +
        "</div>"
      );
    }

    function renderSliderField(fieldId) {
      var step = escapeHtml(localform_admin.strings.slider_step || "Step");

      return (
        '<div class="localform-field-row localform-field-row--slider">' +
        "<label>" +
        escapeHtml(localform_admin.strings.slider || "Slider") +
        "</label>" +
        '<div class="localform-range-inputs">' +
        '<input type="number" name="fields[' +
        fieldId +
        '][min_value]" value="0" step="any">' +
        '<span class="localform-range-sep">–</span>' +
        '<input type="number" name="fields[' +
        fieldId +
        '][max_value]" value="100" step="any">' +
        '<input type="number" name="fields[' +
        fieldId +
        '][slider_step]" value="1" min="0" step="any" aria-label="' +
        step +
        '" placeholder="' +
        step +
        '">' +
        "</div>" +
        '<div class="localform-range-inputs">' +
        '<input type="text" name="fields[' +
        fieldId +
        '][slider_min_label]" value="" placeholder="' +
        escapeHtml(
          localform_admin.strings.slider_min_label ||
            "Label at the low end (optional)",
        ) +
        '">' +
        '<input type="text" name="fields[' +
        fieldId +
        '][slider_max_label]" value="" placeholder="' +
        escapeHtml(
          localform_admin.strings.slider_max_label ||
            "Label at the high end (optional)",
        ) +
        '">' +
        "</div>" +
        // Filled in by bindSlider(): the track as it will be dragged.
        '<div class="localform-slider-preview" aria-hidden="true"></div>' +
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
          (typeIsMatrix(type) ? renderMatrixField(id, type) : "") +
          (type === "allocation" ? renderAllocationField(id) : "") +
          (type === "slider" ? renderSliderField(id) : "") +
          (type === "date_range" ? renderDateRangeField(id, true) : "") +
          (typeIsGradable(type) ? renderQuizField(id, type, [], 1, "") : "") +
          "</div>" +
          '<div class="localform-field-footer"><label class="localform-required-toggle"><input type="checkbox" class="localform-switch-input" name="fields[' +
          id +
          '][required]" value="1"> <span>' +
          escapeHtml(localform_admin.strings.required || "Required") +
          "</span></label>" +
          (typeHasMaxLength(type) ? renderMaxLengthControl(id, "") : "") +
          "</div>" +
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

    var typeMenuSeq = 0;

    // Every enhanced picker parks its own closer here, so the document-level
    // handlers can shut one without knowing how it is wired.
    function closeAllTypeMenus($except) {
      $(".localform-type-menu.is-open").each(function () {
        var $menu = $(this);
        if ($except && $menu.is($except)) {
          return;
        }
        var close = $menu.data("lfCloseTypeMenu");
        if (close) {
          close(false);
        } else {
          $menu.removeClass("is-open");
        }
      });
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

      var strings = localform_admin.strings;
      var listId = "localform-type-list-" + ++typeMenuSeq;
      var searchLabel = strings.search_types || "Search types";

      var $trigger = $(
        '<button type="button" class="localform-type-trigger" aria-haspopup="listbox" aria-expanded="false"></button>',
      );
      var $menu = $('<div class="localform-type-menu"></div>');
      // Focus stays here while the menu is open; the options are pointed at
      // with aria-activedescendant rather than being focused themselves.
      var $search = $(
        '<input type="search" class="localform-type-search" role="combobox" ' +
          'aria-autocomplete="list" aria-expanded="false" autocomplete="off" ' +
          'aria-controls="' +
          listId +
          '" placeholder="' +
          escapeHtml(searchLabel) +
          '" aria-label="' +
          escapeHtml(searchLabel) +
          '">',
      );
      var $list = $(
        '<div class="localform-type-list" role="listbox" id="' +
          listId +
          '"></div>',
      );
      var $empty = $(
        '<p class="localform-type-empty" hidden>' +
          escapeHtml(strings.no_matching_types || "No matching types") +
          "</p>",
      );

      var options = Object.keys(fieldTypes).map(function (type, i) {
        var id = listId + "-opt-" + i;
        var $option = $(
          '<div class="localform-type-option" role="option" aria-selected="false" id="' +
            id +
            '" data-type="' +
            escapeHtml(type) +
            '">' +
            typeIcon(type) +
            '<span class="localform-type-option-label">' +
            escapeHtml(fieldTypes[type]) +
            "</span>" +
            '<span class="dashicons dashicons-yes localform-type-check"></span>' +
            "</div>",
        );
        $list.append($option);
        return {
          type: type,
          id: id,
          $el: $option,
          // Slugs are matched alongside labels, so "date_range" finds the
          // date range type even when the label reads differently. Both the
          // raw slug and its spaced form are held, so either spelling hits.
          haystack: (
            fieldTypes[type] +
            " " +
            type +
            " " +
            type.replace(/_/g, " ")
          ).toLowerCase(),
        };
      });

      var visible = options.slice();
      var activeIndex = -1;

      function scrollActiveIntoView($el) {
        var el = $el[0];
        var box = $list[0];
        if (!el || !box) {
          return;
        }
        if (el.offsetTop < box.scrollTop) {
          box.scrollTop = el.offsetTop;
        } else if (
          el.offsetTop + el.offsetHeight >
          box.scrollTop + box.clientHeight
        ) {
          box.scrollTop = el.offsetTop + el.offsetHeight - box.clientHeight;
        }
      }

      function setActive(index) {
        activeIndex = index;
        options.forEach(function (option) {
          option.$el.removeClass("is-active");
        });
        if (index >= 0 && visible[index]) {
          visible[index].$el.addClass("is-active");
          $search.attr("aria-activedescendant", visible[index].id);
          scrollActiveIntoView(visible[index].$el);
        } else {
          $search.removeAttr("aria-activedescendant");
        }
      }

      function applyFilter(query) {
        var needle = (query || "").trim().toLowerCase();
        visible = [];
        options.forEach(function (option) {
          var hit = needle === "" || option.haystack.indexOf(needle) !== -1;
          option.$el.prop("hidden", !hit);
          if (hit) {
            visible.push(option);
          }
        });
        $empty.prop("hidden", visible.length > 0);
        setActive(visible.length ? 0 : -1);
      }

      function openMenu() {
        $(".localform-field-menu.is-open").removeClass("is-open");
        closeAllTypeMenus($menu);
        $menu.addClass("is-open");
        $trigger.attr("aria-expanded", "true");
        $search.attr("aria-expanded", "true").val("");
        applyFilter("");
        // Opening lands on the type the field already is, so Enter straight
        // away changes nothing.
        var current = $select.val();
        for (var i = 0; i < visible.length; i++) {
          if (visible[i].type === current) {
            setActive(i);
            break;
          }
        }
        $search.trigger("focus");
      }

      function closeMenu(returnFocus) {
        if (!$menu.hasClass("is-open")) {
          return;
        }
        $menu.removeClass("is-open");
        $trigger.attr("aria-expanded", "false");
        $search.attr("aria-expanded", "false");
        setActive(-1);
        if (returnFocus) {
          $trigger.trigger("focus");
        }
      }

      $menu.data("lfCloseTypeMenu", closeMenu);

      function choose(type) {
        $select.val(type).trigger("change");
        closeMenu(true);
      }

      function syncTrigger() {
        var type = $select.val();
        $trigger.html(
          typeIcon(type) +
            '<span class="localform-type-trigger-label">' +
            escapeHtml(fieldTypes[type] || type) +
            "</span>" +
            '<span class="dashicons dashicons-arrow-down-alt2 localform-type-caret"></span>',
        );
        options.forEach(function (option) {
          var selected = option.type === type;
          option.$el.toggleClass("is-selected", selected);
          option.$el.attr("aria-selected", selected ? "true" : "false");
        });
      }

      $trigger.on("click", function (e) {
        e.stopPropagation();
        if ($menu.hasClass("is-open")) {
          closeMenu(false);
        } else {
          openMenu();
        }
      });

      $trigger.on("keydown", function (e) {
        if (e.key === "ArrowDown" && !$menu.hasClass("is-open")) {
          e.preventDefault();
          openMenu();
        }
      });

      // The document handler closes every open menu, so clicks inside this
      // one must not reach it.
      $menu.on("click", function (e) {
        e.stopPropagation();
      });

      $list.on("click", ".localform-type-option", function () {
        choose($(this).attr("data-type"));
      });

      $search.on("input", function () {
        applyFilter($(this).val());
      });

      $search.on("keydown", function (e) {
        if (e.key === "ArrowDown") {
          e.preventDefault();
          if (visible.length) {
            setActive((activeIndex + 1) % visible.length);
          }
        } else if (e.key === "ArrowUp") {
          e.preventDefault();
          if (visible.length) {
            setActive((activeIndex <= 0 ? visible.length : activeIndex) - 1);
          }
        } else if (e.key === "Home") {
          if (visible.length) {
            e.preventDefault();
            setActive(0);
          }
        } else if (e.key === "End") {
          if (visible.length) {
            e.preventDefault();
            setActive(visible.length - 1);
          }
        } else if (e.key === "Enter") {
          // The builder is one big form - Enter here must never submit it.
          e.preventDefault();
          if (activeIndex >= 0 && visible[activeIndex]) {
            choose(visible[activeIndex].type);
          }
        } else if (e.key === "Escape") {
          e.preventDefault();
          closeMenu(true);
        } else if (e.key === "Tab") {
          closeMenu(false);
        }
      });

      $menu.append($search).append($list).append($empty);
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
        var isConsent = newType === "consent";
        var isStatic = isTextBlock || isImageBlock || isSection;
        var isNumber = newType === "number";
        var isRating = newType === "rating";
        var isDateRange = newType === "date_range";
        var isMatrix = typeIsMatrix(newType);
        var $options = $body.find(".localform-field-options");
        var $content = $body.find(".localform-field-row--content");
        var $images = $body.find(".localform-field-row--images");
        var $range = $body.find(".localform-field-row--range");
        var $rating = $body.find(".localform-field-row--rating");
        var $daterange = $body.find(".localform-field-row--daterange");
        var $allocation = $body.find(".localform-field-row--allocation");
        var $slider = $body.find(".localform-field-row--slider");
        var isAllocation = newType === "allocation";
        var isSlider = newType === "slider";
        var $matrix = $body.find(".localform-field-matrix");
        var $footer = $card.find(".localform-field-footer");
        var $maxlength = $footer.find(".localform-maxlength-control");
        var hasMaxLength = typeHasMaxLength(newType);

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

        if ((isTextBlock || isSection || isConsent) && !$content.length) {
          $body.append(
            renderContentField(
              fieldId,
              "",
              isConsent ? localform_admin.strings.consent_placeholder : "",
            ),
          );
        } else if (
          !isTextBlock &&
          !isSection &&
          !isConsent &&
          $content.length
        ) {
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
          bindRating($body.find(".localform-field-row--rating"));
        } else if (!isRating && $rating.length) {
          $rating.remove();
        }

        if (isDateRange && !$daterange.length) {
          $body.append(renderDateRangeField(fieldId, true));
        } else if (!isDateRange && $daterange.length) {
          $daterange.remove();
        }

        // A matrix is rebuilt rather than kept when the type changes: which
        // controls belong to it differs between a Likert and a grid. The
        // statements are carried across by hand so nothing typed is lost.
        if (isMatrix && !$matrix.length) {
          $body.append(renderMatrixField(fieldId, newType));
          bindMatrix($body.find(".localform-field-matrix"));
        } else if (isMatrix && $matrix.length) {
          var kept = $matrix
            .find('.localform-matrix-row input[type="text"]')
            .map(function () {
              return $(this).val();
            })
            .get();
          $matrix.remove();
          $body.append(renderMatrixField(fieldId, newType));
          var $fresh = $body.find(".localform-field-matrix");
          var $list = $fresh.find(".localform-matrix-rows").empty();
          (kept.length ? kept : ["", "", ""]).forEach(function (label) {
            $list.append(renderMatrixRow(fieldId, "", label, newType));
          });
          bindMatrix($fresh);
        } else if (!isMatrix && $matrix.length) {
          $matrix.remove();
        }

        if (isAllocation && !$allocation.length) {
          $body.append(renderAllocationField(fieldId));
          bindAllocation($body.find(".localform-field-row--allocation"));
        } else if (!isAllocation && $allocation.length) {
          $allocation.remove();
        }

        if (isSlider && !$slider.length) {
          $body.append(renderSliderField(fieldId));
          bindSlider($body.find(".localform-field-row--slider"));
        } else if (!isSlider && $slider.length) {
          $slider.remove();
        }

        if (hasMaxLength && !$maxlength.length) {
          $footer.append(renderMaxLengthControl(fieldId, ""));
        } else if (!hasMaxLength && $maxlength.length) {
          $maxlength.remove();
        }

        // The answer key looks different for a choice question and a typed
        // one, so the row is rebuilt rather than shown - carrying the points
        // and the explanation across, since those mean the same either way.
        var $quiz = $body.find(".localform-field-row--quiz");
        var wasGradable = $quiz.length > 0;
        var isGradable = typeIsGradable(newType);

        if (isGradable) {
          var points = wasGradable
            ? $quiz.find('[name$="[quiz_points]"]').val()
            : 1;
          var feedback = wasGradable
            ? $quiz.find('[name$="[quiz_feedback]"]').val()
            : "";
          var typed = wasGradable
            ? $quiz.find('[name$="[quiz_answers_text]"]').val() || ""
            : "";

          $quiz.remove();
          $body.append(
            renderQuizField(
              fieldId,
              newType,
              typed === "" ? [] : typed.split("\n"),
              points,
              feedback,
            ),
          );
        } else if (wasGradable) {
          $quiz.remove();
        }
      });

      bindOptions($card.find(".localform-field-options"));
      bindImageBlock($card.find(".localform-field-row--images"));
      bindMatrix($card.find(".localform-field-matrix"));
      bindRating($card.find(".localform-field-row--rating"));
      bindSlider($card.find(".localform-field-row--slider"));
      bindAllocation($card.find(".localform-field-row--allocation"));
    }

    function bindImageBlock($imagesRow) {
      if (!$imagesRow.length) {
        return;
      }

      var $preview = $imagesRow.find(".localform-image-block-preview");
      var fieldId = $imagesRow
        .closest(".localform-field-card")
        .data("field-id");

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

    // A Net Promoter question fixes its own range at nought to ten - that is
    // what makes the score comparable with anybody else's - so the range
    // inputs stand aside while it is selected rather than sitting there
    // offering a setting that would be overruled on save.
    function bindRating($rating) {
      if (!$rating.length) {
        return;
      }

      var $style = $rating.find('select[name$="[rating_style]"]');
      var $preview = $rating.find(".localform-rating-preview");

      function syncStyle() {
        var style = $style.val();
        var isNps = style === "nps";
        $rating.toggleClass("is-nps", isNps);

        // A Net Promoter question fixes its own range at nought to ten, so the
        // preview shows the scale that will be asked, not the one the boxes
        // beside it are set to.
        var min = isNps
          ? 0
          : parseInt($rating.find('input[name$="[rating_min]"]').val(), 10);
        var max = isNps
          ? 10
          : parseInt($rating.find('input[name$="[rating_max]"]').val(), 10);

        $preview.html(renderRatingPreview(min, max, style));
      }

      $style.off("change").on("change", syncStyle);
      $rating
        .find('input[name$="[rating_min]"], input[name$="[rating_max]"]')
        .off("input.localformRating")
        .on("input.localformRating", syncStyle);
      syncStyle();
    }

    // The track as it will be dragged, under the numbers that set it out.
    function bindSlider($slider) {
      if (!$slider.length) {
        return;
      }

      var $preview = $slider.find(".localform-slider-preview");

      function syncSlider() {
        var min = parseFloat($slider.find('input[name$="[min_value]"]').val());
        var max = parseFloat($slider.find('input[name$="[max_value]"]').val());
        var low = $slider.find('input[name$="[slider_min_label]"]').val();
        var high = $slider.find('input[name$="[slider_max_label]"]').val();

        if (isNaN(min) || isNaN(max) || max <= min) {
          $preview.empty();
          return;
        }

        // The thumb sits where a slider opens: in the middle, which is also
        // the value a visitor who never touches it submits.
        $preview.html(
          '<div class="localform-slider-track"><span class="localform-slider-thumb"></span></div>' +
            '<div class="localform-slider-ends"><span>' +
            escapeHtml(low || String(min)) +
            "</span><span>" +
            escapeHtml(high || String(max)) +
            "</span></div>",
        );
      }

      $slider
        .find("input")
        .off("input.localformSlider")
        .on("input.localformSlider", syncSlider);
      syncSlider();
    }

    // The unit a constant sum is shared out in is written into each item's
    // box, so the grid reads the way it will be filled in.
    function bindAllocation($allocation) {
      if (!$allocation.length) {
        return;
      }

      var $card = $allocation.closest(".localform-field-card");

      $allocation
        .find("input")
        .off("input.localformAllocation")
        .on("input.localformAllocation", function () {
          decorateMatrix($card.find(".localform-field-matrix"));
        });

      decorateMatrix($card.find(".localform-field-matrix"));
    }

    // The scale as it will be answered: a row of stars, or the numbers that
    // will be there to pick from.
    function renderRatingPreview(min, max, style) {
      if (isNaN(min) || isNaN(max) || max <= min) {
        return "";
      }

      var html = "";
      var value;

      for (value = min; value <= max; value++) {
        html +=
          style === "stars"
            ? '<span class="localform-rating-star dashicons dashicons-star-filled"></span>'
            : '<span class="localform-rating-step">' +
              escapeHtml(String(value)) +
              "</span>";
      }

      return html;
    }

    // The columns a Likert is answered on: a preset's own wording at the
    // chosen width, or the labels typed into a custom scale.
    function likertPresetLabels($matrix) {
      var presets = localform_admin.strings.likert_scale_labels || {};
      var slug = $matrix.find(".localform-likert-scale-select").val();
      var scales = presets[slug] || {};
      var points =
        parseInt($matrix.find(".localform-likert-points-select").val(), 10) || 5;
      // Same fallbacks Likert::preset_labels() makes: the width asked for, the
      // default width, then whatever the preset does have.
      var labels = scales[points] || scales[5];

      if (!labels) {
        var widths = Object.keys(scales);
        labels = widths.length ? scales[widths[0]] : null;
      }

      return (labels || ["1", "2", "3", "4", "5"]).slice();
    }

    // The headings as they stand on screen - the preset a custom scale is
    // about to replace, which is what it starts out as.
    function matrixDrawnLabels($matrix) {
      return $matrix
        .find(
          ".localform-matrix-col:not(.localform-matrix-col--extra) .localform-matrix-col-label",
        )
        .map(function () {
          return $(this).text();
        })
        .get();
    }

    function matrixHeadLabels($matrix) {
      return $matrix
        .find(".localform-matrix-col-input")
        .map(function () {
          return $(this).val();
        })
        .get();
    }

    function matrixStoredLabels($matrix) {
      return $matrix
        .find(".localform-likert-custom-store input")
        .map(function () {
          return $(this).val();
        })
        .get();
    }

    function matrixColumnHtml(fieldId, label) {
      return (
        '<div class="localform-matrix-col">' +
        '<input type="text" class="localform-matrix-col-input" name="fields[' +
        fieldId +
        '][likert_labels][]" value="' +
        escapeHtml(label || "") +
        '" placeholder="' +
        escapeHtml(localform_admin.strings.likert_column || "Column label") +
        '">' +
        '<button type="button" class="localform-remove-matrix-col" title="' +
        escapeHtml(
          localform_admin.strings.likert_remove_column || "Remove column",
        ) +
        '"><span class="dashicons dashicons-no-alt"></span></button>' +
        "</div>"
      );
    }

    // Narrowest and widest a custom scale may be - Likert::MIN_POINTS and
    // Likert::MAX_POINTS, which the save enforces either way.
    var LIKERT_MIN_POINTS = 2;
    var LIKERT_MAX_POINTS = 10;

    // Draws the grid a matrix question is set up in: the column headings along
    // the top and an answer cell under each of them on every row, so the card
    // shows the question being built rather than a list of settings that
    // describe it.
    //
    // Everything drawn here is derived - from the scale, from the options list
    // or from the items themselves - so it is thrown away and redrawn whenever
    // one of those changes. The one exception is a custom scale, whose labels
    // *are* the column headings: those are inputs that post, and they are
    // parked in the hidden store while a preset is selected instead.
    function decorateMatrix($matrix) {
      if (!$matrix.length) {
        return;
      }

      var $head = $matrix.find(".localform-matrix-head");
      if (!$head.length) {
        return;
      }

      var type = $matrix.attr("data-matrix-type") || "likert";
      var fieldId = $matrix.closest(".localform-field-card").data("field-id");
      var $card = $matrix.closest(".localform-field-card");
      var isLikert = type === "likert";
      var isCustom = isLikert && $matrix.hasClass("is-custom-scale");
      var $store = $matrix.find(".localform-likert-custom-store");
      var columns = [];
      var editable = false;
      var cell = "";

      if (isLikert) {
        var stored = matrixHeadLabels($matrix);
        if (!stored.length) {
          stored = matrixStoredLabels($matrix);
        }

        if (isCustom) {
          // Switching to Custom starts from the scale being replaced, so the
          // grid is never blank and the wording is there to edit.
          if (stored.length >= LIKERT_MIN_POINTS) {
            columns = stored;
          } else {
            var drawn = matrixDrawnLabels($matrix);
            columns = drawn.length >= LIKERT_MIN_POINTS ? drawn : likertPresetLabels($matrix);
          }
          columns = columns.slice(0, LIKERT_MAX_POINTS);
          while (columns.length < LIKERT_MIN_POINTS) {
            columns.push("");
          }
          editable = true;
          $store.empty();
        } else {
          columns = likertPresetLabels($matrix);
          // Park the typed labels somewhere they still post, so a custom scale
          // survives a save made while a preset is selected.
          $store.empty();
          stored.forEach(function (label) {
            $store.append(
              '<input type="hidden" name="fields[' +
                fieldId +
                '][likert_labels][]" value="' +
                escapeHtml(label) +
                '">',
            );
          });
        }

        cell = "radio";
      } else if (type === "grid" || type === "checkbox_grid") {
        // A grid's columns are its options, edited in the list above.
        columns = $card
          .find('.localform-field-options input[name$="[options][]"]')
          .map(function () {
            return $(this).val();
          })
          .get();
        cell = type === "grid" ? "radio" : "checkbox";
      } else if (type === "allocation") {
        cell = "box";
      }

      var extras = [];
      if (isLikert && $matrix.find(".localform-likert-na-input").is(":checked")) {
        extras.push(localform_admin.strings.likert_na_column || "Not applicable");
      }

      var head = '<div class="localform-matrix-corner"></div>';
      head += '<div class="localform-matrix-cols">';
      columns.forEach(function (label) {
        head += editable
          ? matrixColumnHtml(fieldId, label)
          : '<div class="localform-matrix-col"><span class="localform-matrix-col-label">' +
            escapeHtml(label) +
            "</span></div>";
      });
      extras.forEach(function (label) {
        head +=
          '<div class="localform-matrix-col localform-matrix-col--extra"><span class="localform-matrix-col-label">' +
          escapeHtml(label) +
          "</span></div>";
      });
      head += "</div>";
      if (editable && columns.length < LIKERT_MAX_POINTS) {
        head +=
          '<button type="button" class="localform-add-matrix-col" title="' +
          escapeHtml(localform_admin.strings.likert_add_column || "Add column") +
          '"><span class="dashicons dashicons-plus-alt2"></span></button>';
      }

      // A statement that has been left blank is dropped on save, so what
      // counts here is what has actually been typed.
      var typed = $matrix
        .find('.localform-matrix-row input[type="text"]')
        .filter(function () {
          return ($(this).val() || "").trim() !== "";
        }).length;

      $matrix.toggleClass("has-no-statements", typed === 0);
      $matrix.toggleClass("has-grid", columns.length + extras.length > 0);
      $matrix.toggleClass("is-editable-scale", editable);
      $head.html(columns.length + extras.length ? head : "");

      // One cell per column on every row, plus the box a constant sum is
      // shared out in - which has no columns of its own.
      var unit = $card.find(".localform-allocation-unit").val() || "";
      var cells = "";
      if (cell === "box") {
        cells =
          '<div class="localform-matrix-cells"><span class="localform-matrix-box">0</span>' +
          (unit
            ? '<span class="localform-matrix-unit">' +
              escapeHtml(unit) +
              "</span>"
            : "") +
          "</div>";
      } else if (columns.length + extras.length) {
        cells = '<div class="localform-matrix-cells">';
        columns.concat(extras).forEach(function () {
          cells +=
            '<span class="localform-matrix-cell"><span class="localform-matrix-dot localform-matrix-dot--' +
            cell +
            '"></span></span>';
        });
        cells += "</div>";
      }

      $matrix.find(".localform-matrix-row").each(function () {
        var $row = $(this);
        $row.find(".localform-matrix-cells").remove();
        if (cells) {
          $row.find(".localform-remove-matrix-row").before(cells);
        }
      });
    }

    // The statements list, and the one thing the scale controls have to do:
    // a custom scale is typed out, a preset one is chosen by width, and only
    // the control that applies is on screen. Every one of them redraws the
    // grid, because every one of them changes what the question will look
    // like to whoever answers it.
    function bindMatrix($matrix) {
      if (!$matrix.length) {
        return;
      }

      var $scale = $matrix.find(".localform-likert-scale-select");

      function syncScale() {
        $matrix.toggleClass("is-custom-scale", $scale.val() === "custom");
      }

      function redraw() {
        decorateMatrix($matrix);
      }

      $scale.off("change").on("change", function () {
        syncScale();
        redraw();
      });

      $matrix
        .find(".localform-likert-points-select, .localform-likert-na-input")
        .off("change.localformMatrix")
        .on("change.localformMatrix", redraw);

      $matrix
        .off("input.localformMatrixRow")
        .on(
          "input.localformMatrixRow",
          '.localform-matrix-row input[type="text"]',
          redraw,
        );

      $matrix
        .off("click.localformMatrixCol")
        .on("click.localformMatrixCol", ".localform-add-matrix-col", function () {
          var fieldId = $matrix
            .closest(".localform-field-card")
            .data("field-id");
          $matrix.find(".localform-matrix-cols").append(matrixColumnHtml(fieldId, ""));
          redraw();
          $matrix.find(".localform-matrix-col-input").last().focus();
        })
        .on("click.localformMatrixCol", ".localform-remove-matrix-col", function () {
          if ($matrix.find(".localform-matrix-col-input").length <= LIKERT_MIN_POINTS) {
            return;
          }
          $(this).closest(".localform-matrix-col").remove();
          redraw();
        });

      $matrix
        .find(".localform-add-matrix-row")
        .off("click")
        .on("click", function () {
          var fieldId = $matrix
            .closest(".localform-field-card")
            .data("field-id");
          var $row = $(
            renderMatrixRow(
              fieldId,
              "",
              "",
              $matrix.attr("data-matrix-type") || "likert",
            ),
          );
          $matrix.find(".localform-matrix-rows").append($row);
          bindMatrixRow($row);
          redraw();
          $row.find('input[type="text"]').focus();
        });

      $matrix.find(".localform-matrix-row").each(function () {
        bindMatrixRow($(this));
      });

      syncScale();
      redraw();
    }

    function bindMatrixRow($row) {
      $row
        .find(".localform-remove-matrix-row")
        .off("click")
        .on("click", function () {
          var $matrix = $row.closest(".localform-field-matrix");
          $row.remove();
          decorateMatrix($matrix);
        });
    }

    function bindOptions($options) {
      if (!$options.length) {
        return;
      }

      // A grid's columns are its options, so the grid below follows the list
      // as it is typed rather than only after the form is saved.
      function redrawGrid() {
        decorateMatrix(
          $options.closest(".localform-field-card").find(".localform-field-matrix"),
        );
      }

      $options
        .find(".localform-add-option")
        .off("click")
        .on("click", function () {
          var fieldId = $options
            .closest(".localform-field-card")
            .data("field-id");
          var index = $options.find(".localform-option-row").length;
          var $row = $(renderOptionRow(fieldId, "", index, false));
          $options.find(".localform-options-list").append($row);
          bindOptionRow($row, $options);
          renumberOptions($options);
          redrawGrid();
          $row.find('input[type="text"]').focus();
        });

      $options
        .off("input.localformGrid")
        .on(
          "input.localformGrid",
          'input[name$="[options][]"]',
          redrawGrid,
        );

      $options.find(".localform-option-row").each(function () {
        bindOptionRow($(this), $options);
      });

      renumberOptions($options);
      redrawGrid();
    }

    function bindOptionRow($row, $options) {
      $row
        .find(".localform-remove-option")
        .off("click")
        .on("click", function () {
          var $list = $options || $row.closest(".localform-field-options");
          var $card = $row.closest(".localform-field-card");
          $row.remove();
          renumberOptions($list);
          decorateMatrix($card.find(".localform-field-matrix"));
        });
    }

    function escapeHtml(text) {
      var div = document.createElement("div");
      div.textContent = text;
      return div.innerHTML;
    }

    // Quiz mode. The answer keys are always in the DOM and always post; this
    // only decides whether they are on screen, so a form saved with quiz mode
    // off keeps the key it was given - the same bargain light mode makes with
    // the delivery settings.
    var $quizToggle = $builder.find("#localform_quiz_enabled");
    if ($quizToggle.length) {
      $quizToggle.on("change", function () {
        $builder.toggleClass("is-quiz-mode", this.checked);
      });
    }

    // Per-form spam settings. Same bargain as quiz mode above: the fields are
    // always in the DOM and always post, and Form::sanitize_security() throws
    // them away unless the override switch is on - so a form switched back to
    // the site settings keeps what it was given if it is switched on again.
    var $securityToggle = $builder.find("#localform_security_override");
    if ($securityToggle.length) {
      var syncSecurity = function () {
        $builder.toggleClass(
          "is-security-override",
          $securityToggle[0].checked,
        );
      };
      $securityToggle.on("change", syncSecurity);
      syncSecurity();
    }

    // Access mode. Same bargain as quiz mode above: the role boxes and the
    // message are always in the DOM and always post, so a form switched back
    // to public keeps the roles it was given rather than losing them to a
    // radio button. `data-shown-when` lists the modes a block belongs to.
    var $accessModes = $builder.find(
      '.localform-access-modes input[name="access"]',
    );
    if ($accessModes.length) {
      var $accessCard = $builder.find("#localform-section-form-access");

      var syncAccessMode = function () {
        var mode = $accessModes.filter(":checked").val() || "public";

        $accessCard.find("[data-shown-when]").each(function () {
          var modes = ($(this).attr("data-shown-when") || "").split(/\s+/);
          $(this).toggle(modes.indexOf(mode) !== -1);
        });
      };

      $accessModes.on("change", syncAccessMode);
      syncAccessMode();
    }

    $(document).on("click", function () {
      $(".localform-field-menu.is-open").removeClass("is-open");
      closeAllTypeMenus();
      closeAddMenu();
    });

    // The "+" under the last question. On its own it adds a blank question,
    // which is all the free plugin has to offer. Add-ons (Pro's field
    // templates) register extra ways to add one on window.localformAddMenu:
    //   { label, description, icon, onSelect }         - a single entry, or
    //   { render: function ($menu, close, addField) }  - a group of them.
    // As soon as there is anything registered the button opens a menu whose
    // first entry is the blank question, so nothing is buried by an add-on.
    var $addWrap = $builder.find(".localform-add-question-wrap");
    var $addBtn = $builder.find(".localform-add-question-btn");
    var $addMenu = $addWrap.find(".localform-add-menu");

    function addMenuEntries() {
      return Array.isArray(window.localformAddMenu)
        ? window.localformAddMenu
        : [];
    }

    function closeAddMenu() {
      $addMenu.removeClass("is-open").empty();
      $addBtn.attr("aria-expanded", "false");
    }

    function addMenuItem(label, description, icon, onSelect) {
      var $item = $(
        '<button type="button" class="localform-add-menu-item" role="menuitem">' +
          '<span class="dashicons dashicons-' +
          (icon || "plus-alt2") +
          '"></span>' +
          '<span class="localform-add-menu-text">' +
          "<span>" +
          escapeHtml(label) +
          "</span>" +
          (description
            ? "<small>" + escapeHtml(description) + "</small>"
            : "") +
          "</span>" +
          "</button>",
      );

      $item.on("click", function () {
        closeAddMenu();
        onSelect();
      });

      return $item;
    }

    function openAddMenu(entries) {
      $addMenu.empty().append(
        addMenuItem(
          localform_admin.strings.new_question || "New question",
          "",
          "plus-alt2",
          function () {
            addField("text");
          },
        ),
      );

      entries.forEach(function (entry) {
        if (typeof entry.render === "function") {
          entry.render($addMenu, closeAddMenu, addField);
          return;
        }
        if (entry.label && typeof entry.onSelect === "function") {
          $addMenu.append(
            addMenuItem(
              entry.label,
              entry.description,
              entry.icon,
              entry.onSelect,
            ),
          );
        }
      });

      $addMenu.addClass("is-open");
      $addBtn.attr("aria-expanded", "true");
    }

    $addBtn.on("click", function (e) {
      e.stopPropagation();

      var entries = addMenuEntries();

      if (!entries.length || !$addMenu.length) {
        addField("text");
        return;
      }

      if ($addMenu.hasClass("is-open")) {
        closeAddMenu();
        return;
      }

      $(".localform-field-menu.is-open").removeClass("is-open");
      closeAllTypeMenus();
      openAddMenu(entries);
    });

    $addMenu.on("click", function (e) {
      e.stopPropagation();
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
      var topBarHeight =
        $builder.find(".localform-top-bar").outerHeight() || 64;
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
      // Lets a panel that only has work to do while it is on screen - the
      // Design tab's preview - find out without watching every tab itself.
      $(document).trigger("localform:tab", [target]);
    });

    // Anything anywhere on the screen can send someone to a tab by carrying
    // data-tab-target. The Design button in the top bar is the reason this
    // exists: Design used to open there, so the button stays and now points
    // at the tab that replaced it.
    $builder.on("click", "[data-tab-target]", function () {
      var target = $(this).data("tab-target");
      $tabs.filter('[data-tab="' + target + '"]').trigger("click");
    });

    // Settings sidebar nav - built lazily the first time the Settings tab
    // is opened so that any Pro-added cards are already in the DOM.
    var settingsNavBuilt = false;
    // Replaced with the scroll-spy once the nav exists, so anything that
    // shows or hides a card can ask the nav to catch up with it.
    var refreshSettingsNav = function () {};
    // Cards on the Settings tab. Each one grows a header that carries its
    // on/off switch and a line of what it is currently set to, and folds its
    // body away while that switch is off.
    //
    // Built by reading the page rather than from a list, for the same reason
    // the section menu below is: a panel opened with Settings_Card::open()
    // gets the header, the fold and its menu entry without registering
    // anything anywhere. A card names its master switch in
    // `data-localform-master`; one with no single on/off switch names nothing
    // and stays open, which is the right answer for General and Event Details
    // rather than an oversight.
    //
    // Nothing here changes what posts. The master switch is MOVED into the
    // header - the same input, the same name, still inside the form - and a
    // folded body is hidden, never detached. That is the bargain light mode
    // and the site-wide feature switches already make, and it is what makes
    // folding safe to do on a card somebody has half filled in.
    //
    // Summary lines live in a registry keyed by card id so an add-on can
    // describe its own card. A card with no entry falls back to On/Off from
    // its master switch; one with neither says nothing.
    window.localformSettingsSummaries = window.localformSettingsSummaries || {};

    function settingsStrings() {
      return (window.localform_admin && window.localform_admin.strings) || {};
    }

    function isChecked(id) {
      var el = id ? document.getElementById(id) : null;
      return !!(el && el.checked);
    }

    // Reads like a sentence of settings rather than a table: "Max 40 · closes
    // 12 Mar". Empty parts drop out, so a form that set one of the two does
    // not get a stray separator.
    function joinSummary(parts) {
      var kept = [];
      parts.forEach(function (part) {
        if (part) {
          kept.push(part);
        }
      });
      return kept.join(" · ");
    }

    // A date input holds an ISO value; this is the one place the tab turns one
    // into something to read. Anchored at midday so a timezone an hour behind
    // cannot roll it back a day.
    function shortDate(value) {
      if (!value) {
        return "";
      }
      var date = new Date(String(value).slice(0, 10) + "T12:00:00");
      if (isNaN(date.getTime())) {
        return String(value);
      }
      try {
        return date.toLocaleDateString(undefined, {
          day: "numeric",
          month: "short",
        });
      } catch (e) {
        return String(value);
      }
    }

    var coreSummariesRegistered = false;
    function registerCoreSummaries() {
      if (coreSummariesRegistered) {
        return;
      }
      coreSummariesRegistered = true;

      var s = settingsStrings();
      var registry = window.localformSettingsSummaries;

      var core = {
        "localform-section-appearance": function () {
          return joinSummary([
            isChecked("localform_use_theme_style")
              ? s.summary_theme_style
              : s.summary_fullscreen,
            isChecked("localform_show_event_card")
              ? s.summary_event_card_on
              : s.summary_event_card_off,
            isChecked("localform_light_mode") ? s.summary_light_mode : "",
          ]);
        },

        "localform-section-form-access": function ($card) {
          var $mode = $card.find('input[name="access"]:checked');
          if (!$mode.length) {
            return "";
          }
          return $mode
            .closest("label")
            .find(".localform-access-mode-label")
            .text()
            .trim();
        },

        "localform-section-event": function ($card) {
          var start = $card.find("#localform_event_date").val();
          if (!start) {
            return s.summary_no_date || "";
          }
          var end = $card.find("#localform_event_end_date").val();
          var time = $card.find("#localform_event_time").val();
          var when = shortDate(start);
          if (end && end !== start) {
            when += " – " + shortDate(end);
          }
          return joinSummary([when, time || ""]);
        },

        "localform-section-limits": function ($card) {
          if (!isChecked("localform_accepting_responses")) {
            return s.summary_closed || "";
          }
          var max = $card.find("#localform_max_submissions").val();
          var closes = $card.find("#localform_registration_closes").val();
          return (
            joinSummary([
              max ? String(s.summary_max || "Max %s").replace("%s", max) : "",
              closes
                ? String(s.summary_closes || "closes %s").replace(
                    "%s",
                    shortDate(closes),
                  )
                : "",
            ]) ||
            s.summary_open ||
            ""
          );
        },

        "localform-section-notifications": function () {
          var admin = isChecked("localform_notify_admin");
          var confirmation = isChecked("localform_confirmation_enabled");
          if (!admin && !confirmation) {
            return s.summary_no_emails || "";
          }
          return joinSummary([
            confirmation ? s.summary_confirmation_on : "",
            admin ? s.summary_admin_on : "",
          ]);
        },

        "localform-section-spam": function () {
          return isChecked("localform_security_override")
            ? s.summary_own_spam || ""
            : s.summary_site_spam || "";
        },

        "localform-section-quiz": function ($card) {
          if (!isChecked("localform_quiz_enabled")) {
            return s.summary_off || "";
          }
          var pass = $card.find("#localform_quiz_pass_mark").val();
          return pass
            ? String(s.summary_pass_mark || "Pass mark %s%").replace("%s", pass)
            : s.summary_graded || "";
        },

        "localform-section-custom-fields": function ($card) {
          var filled = $card
            .find(
              '.localform-custom-field-row input[name="custom_fields[key][]"]',
            )
            .filter(function () {
              return this.value.trim() !== "";
            }).length;

          if (!filled) {
            return s.summary_none || "";
          }
          if (filled === 1) {
            return s.summary_one_pair || "1 pair";
          }
          return String(s.summary_n_pairs || "%d pairs").replace("%d", filled);
        },
      };

      // An add-on that registered first keeps its entry: a card's own plugin
      // knows better than this map what is worth saying about it.
      Object.keys(core).forEach(function (id) {
        if (!registry[id]) {
          registry[id] = core[id];
        }
      });
    }

    // Every card on the tab, in page order, with what the nav needs to draw a
    // dot beside it. Filled by buildSettingsCards(), read by updateNav().
    var settingsCards = {};

    function buildSettingsCards($inner) {
      registerCoreSummaries();

      var s = settingsStrings();
      var chevron =
        '<span class="localform-settings-card-chevron" aria-hidden="true">' +
        '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">' +
        '<polyline points="9 6 15 12 9 18"></polyline></svg></span>';

      $inner.children(".localform-settings-card").each(function (i) {
        var $card = $(this);
        var $h3 = $card.children("h3").first();
        if (!$h3.length) {
          return;
        }

        var id = $card.attr("id") || "localform-section-auto-" + i;
        $card.attr("id", id);

        // Looked up by id rather than through a selector: the value comes
        // from an add-on's markup, and a stray character in it would throw
        // out of Sizzle and take the whole tab with it.
        var masterId = $card.attr("data-localform-master") || "";
        var masterEl = masterId ? document.getElementById(masterId) : null;
        var $master =
          masterEl && $card[0].contains(masterEl) ? $(masterEl) : $();

        var $head = $('<div class="localform-settings-card-head"></div>');
        var $summary = $(
          '<span class="localform-settings-card-summary"></span>',
        );
        var $rest = $h3.nextAll();

        // The same class marks the card as "the builder has been through
        // this one". `.localform-settings-card` is shared with the site-wide
        // Settings screen, which has no JS building headers for it and must
        // keep the padding and the underlined heading it has always had.
        $card.addClass("has-head");
        $h3.before($head);
        if ($rest.length) {
          $rest.wrapAll('<div class="localform-settings-card-body"></div>');
        }
        var $body = $card.children(".localform-settings-card-body");

        // A master that is not on the page leaves the card open. Payments
        // before a provider is connected renders the explanation and none of
        // the controls: folding away the reason why would be the one thing
        // that screen must not do. A card with nothing under its heading has
        // nothing to fold either.
        var hasMaster = $master.length === 1 && $body.length === 1;

        var entry = {
          id: id,
          $card: $card,
          master: hasMaster ? $master : null,
        };
        settingsCards[id] = entry;

        var setSummary = function () {
          var fn = window.localformSettingsSummaries[id];
          var text = "";
          if (typeof fn === "function") {
            try {
              text = fn($card) || "";
            } catch (e) {
              text = "";
            }
          } else if (hasMaster) {
            text = $master[0].checked
              ? s.summary_on || ""
              : s.summary_off || "";
          }
          $summary.text(text);
        };
        entry.setSummary = setSummary;

        if (!hasMaster) {
          $head.append($h3).append($summary);
          setSummary();
          return;
        }

        var bodyId = id + "-body";
        $body.attr("id", bodyId);

        var $fold = $(
          '<button type="button" class="localform-settings-card-fold" aria-controls="' +
            bodyId +
            '"></button>',
        );
        $fold.append(chevron).append($h3);
        $head.append($fold).append($summary);

        // The switch moves out of the body and into the header. Its label
        // stays behind with the sentence it was written as - "Keep taking
        // registrations once the form is full" says more than the card title
        // does - and still works, because a label reaches its input by `for`
        // wherever the input has got to.
        var $label = $master.closest("label");
        var labelText = $label.text().trim();
        if (labelText) {
          $master.attr("aria-label", labelText);
        }
        $label.addClass("localform-toggle-master-moved");

        // A tick box that posts nothing when unticked is usually paired with a
        // hidden field of the same name carrying "0", so the save handler can
        // tell "switched off" from "not on the screen". That only works while
        // the hidden one comes first: PHP keeps the last value it is given for
        // a repeated name.
        //
        // The header is built above the body, so moving the switch on its own
        // put it in front of its own fallback and every save read 0 - the
        // Payments and Mailing list switches could not be turned on at all.
        // The pair travels together.
        var masterName = $master.attr("name") || "";
        var $fallback = masterName
          ? $card.find('input[type="hidden"]').filter(function () {
              return this.name === masterName;
            })
          : $();

        $head.append($fallback).append($master);

        var setFolded = function (folded) {
          $card.toggleClass("is-folded", folded);
          $card.data("lfFolded", folded);
          $fold.attr("aria-expanded", folded ? "false" : "true");
        };
        entry.setFolded = setFolded;

        $fold.on("click", function () {
          setFolded(!$card.hasClass("is-folded"));
        });

        $master.on("change", function () {
          // Turning a feature on opens it in the same gesture: nobody switches
          // something on in order to leave it alone.
          setFolded(!this.checked);
          setSummary();
          // The dot beside this card in the section menu just changed.
          refreshSettingsNav();
        });

        setFolded(!$master[0].checked);
        setSummary();
      });

      // Rows that belong to a switch above them. Same bargain as the fold: the
      // inputs stay in the DOM and keep posting, so a confirmation email
      // switched off for a fortnight comes back with its subject line intact.
      $inner.find("[data-localform-shown-when]").each(function () {
        var $block = $(this);
        var source = document.getElementById(
          $block.attr("data-localform-shown-when"),
        );
        if (!source) {
          return;
        }
        var sync = function () {
          $block.toggleClass("is-dependent-hidden", !source.checked);
        };
        $(source).on("change", sync);
        sync();
      });

      // Any change anywhere on the tab can move a summary - a date typed into
      // Event Details, a pass mark, a custom field key - so they are all
      // recomputed together rather than each wiring up its own listener.
      var refreshSummaries = function () {
        Object.keys(settingsCards).forEach(function (id) {
          settingsCards[id].setSummary();
        });
      };
      $inner.on("change input", "input, select, textarea", refreshSummaries);
    }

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

      // Headers, folds and summaries first: the nav below reads the headings
      // this moves, and an add-on's card has to be wrapped before it is
      // listed.
      buildSettingsCards($inner);

      var sectionIcons = {
        "localform-section-general": "admin-settings",
        "localform-section-appearance": "admin-appearance",
        "localform-section-event": "calendar-alt",
        "localform-section-limits": "chart-bar",
        "localform-section-form-access": "lock",
        "localform-section-notifications": "email-alt",
        "localform-section-custom-fields": "rest-api",
        "localform-section-quiz": "welcome-learn-more",
        "localform-section-spam": "shield",
        // Cards an add-on renders through localform_admin_settings_after_event_card.
        // Listed here rather than looked up from the add-on, because this map
        // is only a nicety: anything not named falls back to a generic icon,
        // so a card from an add-on this does not know about still appears.
        "localform-section-event-dates": "calendar",
        "localform-section-event-prices": "tag",
        "localform-section-group": "groups",
        "localform-section-payments": "money-alt",
        "localform-section-waitlist": "clock",
        "localform-section-scheduled-export": "download",
        "localform-section-mailing-list": "email",
      };

      // A flat list of everything on this tab runs to fourteen entries on a
      // site with the add-on, which is a list you read rather than scan. The
      // groups are what somebody is actually looking for: what the form is,
      // what the event is, and what happens to the answers.
      //
      // Same shape as the icons above, and the same fallback: a card this
      // does not know about is listed under "More" rather than dropped, so an
      // add-on's own card is never invisible for want of an entry here.
      var navStrings = (localform_admin && localform_admin.strings) || {};

      var sectionGroupOrder = [
        { key: "form", label: navStrings.settings_group_form || "Form" },
        {
          key: "event",
          label: navStrings.settings_group_event || "Event & booking",
        },
        {
          key: "responses",
          label: navStrings.settings_group_responses || "Responses",
        },
        { key: "more", label: navStrings.settings_group_more || "More" },
      ];

      var sectionGroups = {
        "localform-section-general": "form",
        "localform-section-appearance": "form",
        "localform-section-form-access": "form",
        "localform-section-quiz": "form",
        // Webhook metadata rather than anything about the form itself, so it
        // sits with the other settings about what leaves the site.
        "localform-section-custom-fields": "responses",
        "localform-section-event": "event",
        "localform-section-event-dates": "event",
        "localform-section-group": "event",
        "localform-section-event-prices": "event",
        "localform-section-limits": "event",
        "localform-section-payments": "event",
        "localform-section-waitlist": "event",
        "localform-section-notifications": "responses",
        "localform-section-scheduled-export": "responses",
        "localform-section-spam": "responses",
        "localform-section-mailing-list": "responses",
      };

      var sections = [];
      $inner.find("> .localform-settings-card").each(function (i) {
        var $card = $(this);
        var $h3 = $card
          .find("> .localform-settings-card-head h3, > h3")
          .first();
        if (!$h3.length) {
          return;
        }

        var id = $card.attr("id") || "localform-section-auto-" + i;
        $card.attr("id", id);

        sections.push({
          id: id,
          label: $h3.text().trim(),
          icon: sectionIcons[id] || "admin-generic",
          group: sectionGroups[id] || "more",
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
      // Groups in a fixed order; cards within a group in the order the page
      // has them, so the list still reads down the tab rather than being
      // sorted twice.
      sectionGroupOrder.forEach(function (group) {
        var members = sections.filter(function (s) {
          return s.group === group.key;
        });

        if (!members.length) {
          return;
        }

        var $heading = $(
          '<p class="localform-settings-nav-group">' +
            escapeHtml(group.label) +
            "</p>",
        );
        $nav.append($heading);
        group.$heading = $heading;
        group.members = members;

        members.forEach(function (s) {
          var $item = $(
            '<button type="button" class="localform-settings-nav-item">' +
              '<span class="dashicons dashicons-' +
              s.icon +
              '"></span>' +
              '<span class="localform-settings-nav-label">' +
              escapeHtml(s.label) +
              "</span>" +
              '<span class="localform-settings-nav-dot" hidden></span>' +
              "</button>",
          );
          s.$dot = $item.find(".localform-settings-nav-dot");
          $item.on("click", function () {
            var $target = $("#" + s.id);
            if (!$target.length) {
              return;
            }
            var top = $target.offset().top - 96 - 16;
            $("html, body").animate({ scrollTop: Math.max(0, top) }, 220);
          });
          s.$item = $item;
          $nav.append($item);
        });
      });

      // Fourteen cards and something like a hundred controls is past the
      // distance anybody scans, so the column gets a way to ask for one of
      // them by name. It filters the cards, and the menu follows because
      // updateNav() already drops an entry for a card that is not on screen.
      var $filter = $(
        '<div class="localform-settings-filter">' +
          '<svg class="localform-settings-filter-icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">' +
          '<circle cx="11" cy="11" r="7"></circle>' +
          '<line x1="16.5" y1="16.5" x2="21" y2="21"></line>' +
          "</svg>" +
          '<input type="search" class="localform-settings-filter-input">' +
          "</div>",
      );
      var $filterInput = $filter.find("input");
      $filterInput.attr({
        placeholder: navStrings.settings_filter || "Filter settings",
        "aria-label": navStrings.settings_filter || "Filter settings",
      });

      var $empty = $(
        '<p class="localform-settings-filter-empty" hidden>' +
          escapeHtml(
            navStrings.settings_filter_none || "Nothing matches that.",
          ) +
          "</p>",
      );

      $filterInput.on("input search", function () {
        var query = this.value.trim().toLowerCase();
        var hits = 0;

        $inner.children(".localform-settings-card").each(function () {
          var $card = $(this);

          if (!query) {
            $card.removeClass("is-filtered-out");
            // Back to the state the card's own switch asks for, so clearing
            // the box does not leave the tab unfolded end to end.
            var entry = settingsCards[$card.attr("id")];
            if (entry && entry.setFolded && entry.master) {
              entry.setFolded(!entry.master[0].checked);
            }
            return;
          }

          var hit = $card.text().toLowerCase().indexOf(query) !== -1;
          $card.toggleClass("is-filtered-out", !hit);
          if (hit) {
            hits++;
            // A match inside a folded body is a match nobody can see.
            $card.removeClass("is-folded");
          }
        });

        $empty.prop("hidden", !query || hits > 0);
        updateNav();
      });

      // Wrap nav + settings inner in a two-column grid wrapper.
      var $wrapper = $('<div class="localform-settings-nav-wrapper"></div>');
      var $navCol = $('<div class="localform-settings-nav-col"></div>');
      $inner.before($wrapper);
      $navCol.append($filter).append($nav);
      $wrapper.append($navCol).append($inner);
      $inner.prepend($empty);

      // Scroll-spy: highlight the nav item whose section is nearest the top.
      //
      // Hidden cards are stepped over rather than measured. Custom Fields is
      // hidden while the form is in light mode, and jQuery reports an offset
      // of 0 for anything that is not laid out - which sits above every
      // scroll position there is, so the hidden card would win the
      // comparison from the moment the tab opened and leave a section nobody
      // can see marked as the one being read. Their nav items go with them:
      // an entry that scrolls nowhere is not worth clicking.
      function updateNav() {
        var scrollTop = $(window).scrollTop() + 120;
        // The last section is usually too short to ever reach the line the
        // comparison above draws, so the bottom of the page selects it.
        var atBottom =
          $(window).scrollTop() + $(window).height() >=
          $(document).height() - 2;

        var first = null;
        var last = null;
        var activeId = null;
        var visibleCount = 0;

        sections.forEach(function (s) {
          var $el = $("#" + s.id);
          var visible =
            $el.length > 0 &&
            $el.is(":visible") &&
            !$el.hasClass("is-filtered-out");

          s.$item.toggle(visible);

          if (s.$dot) {
            var entry = settingsCards[s.id];
            s.$dot.prop(
              "hidden",
              !(entry && entry.master && entry.master[0].checked),
            );
          }

          if (!visible) {
            return;
          }

          visibleCount++;
          first = first || s.id;
          last = s.id;

          if ($el.offset().top <= scrollTop) {
            activeId = s.id;
          }
        });

        // The nav earns its column only once there is enough to jump between.
        // The build-time check above counts every card that exists; this one
        // counts the cards actually on screen, which is the number that moves
        // when features are switched off site-wide or light mode is flipped.
        // Below the threshold the wrapper drops to a single column, exactly as
        // it does on a narrow screen.
        $wrapper.toggleClass("is-nav-collapsed", visibleCount < 3);

        if (atBottom) {
          activeId = last;
        }

        // Nothing has crossed the line yet: the top of the page is still the
        // first section.
        activeId = activeId || first;

        sections.forEach(function (s) {
          s.$item.toggleClass("is-active", s.id === activeId);
        });

        // A heading over nothing is worse than no heading: light mode hides
        // Custom Fields, and an unlicensed add-on hides every card it drew.
        sectionGroupOrder.forEach(function (group) {
          if (!group.$heading) {
            return;
          }

          var anyVisible = (group.members || []).some(function (s) {
            return s.$item.is(":visible");
          });

          group.$heading.toggle(anyVisible);
        });
      }

      refreshSettingsNav = updateNav;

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

    // Light mode: hide the delivery details (webhook URL, redirect URL,
    // custom fields) as soon as the switch is flipped, without a save. The
    // inputs stay in the DOM and keep posting - only the CSS class changes.
    var $lightMode = $builder.find("#localform_light_mode");
    var $settingsPanel = $builder.find(".localform-builder-settings");

    if ($lightMode.length && $settingsPanel.length) {
      $lightMode.on("change", function () {
        $settingsPanel.toggleClass("is-light-mode", $(this).prop("checked"));
        // A card just appeared or disappeared underneath the nav.
        refreshSettingsNav();
      });
    }

    // The palette button in the top bar is the tab shortcut now; the class
    // still tracks whether Design is the tab on screen, so it reads as
    // pressed while you are in there.
    var $designBtn = $builder.find("#localform-design-btn");

    $(document)
      .off("localform:tab.ffDesign")
      .on("localform:tab.ffDesign", function (e, target) {
        $designBtn.toggleClass("is-active", target === "design");
      });

    // "Design has moved" - shown beside that button to whoever knew it as a
    // popover, and never again once they say so. Dismissing posts in the
    // background: this sits on the builder, and a page load would take
    // unsaved edits with it.
    var $designMoved = $builder.find("#localform-design-moved");

    if ($designMoved.length) {
      var dismissDesignHint = function () {
        $designMoved.remove();

        $.post(localform_admin.ajax_url || window.ajaxurl, {
          action: "localform_dismiss_design_hint",
          nonce: localform_admin.design_hint_nonce || "",
        });
      };

      $designMoved
        .find(".localform-design-moved-dismiss")
        .on("click", dismissDesignHint);

      // Opening the tab settles it too - whether that was the pointer's own
      // "Take me there" or somebody finding it unaided. Which is why the
      // button beside it carries only data-tab-target and is not wired up
      // here: dismissing on click would take it out of the DOM before the
      // delegated navigation handler further up could see the event.
      //
      // Bound with .on rather than .one because it is the Design tab
      // specifically that settles it - .one would be spent on whichever tab
      // happened to be opened first.
      $(document)
        .off("localform:tab.ffDesignHint")
        .on("localform:tab.ffDesignHint", function (e, target) {
          if (target === "design") {
            $(document).off("localform:tab.ffDesignHint");
            dismissDesignHint();
          }
        });
    }

    // The builder canvas - the styled, editable form on the Questions tab.
    // Declared ahead of the design controls below, all of which paint into
    // it as well as into the Design tab's preview.
    var $canvas = $("#localform-builder-canvas");

    // ---------------------------------------------------------------------
    // The three pictures a form can carry
    //
    // The page behind it, the cover photo across the top of the card, and a
    // logo of its own in place of the site's. One picker serves all three -
    // they ask the same question, and the markup PHP prints for them is the
    // same field three times. What differs is where the chosen picture is
    // painted while the Design tab is open, which is what `painters` below
    // holds, keyed by the setting each picker writes.
    // ---------------------------------------------------------------------

    var painters = {
      // The background is a property, so it can be nudged straight onto both
      // the canvas and the rendered form in the frame.
      background_image: function (url) {
        [$canvas[0], previewForm()].forEach(function (el) {
          if (!el) {
            return;
          }

          el.style.backgroundImage = url ? "url(" + url + ")" : "";
          el.style.backgroundSize = url ? "cover" : "";
          el.style.backgroundPosition = url ? "center" : "";
        });
      },

      // The cover and the logo are elements, not properties. The canvas keeps
      // both in the page, empty and hidden, so choosing one shows instantly
      // there; the frame is a rendered document, so it is re-rendered instead
      // rather than have this file learn to build the markup a second time.
      cover_image: function (url) {
        $canvas
          .find(".localform-canvas-cover")
          .toggle(!!url)
          .find("img")
          .attr("src", url);
        settleDesignPreview();
      },

      logo_image: function (url) {
        var $logo = $canvas.find(".localform-canvas-logo");
        var src = url || $logo.data("site-logo") || "";

        $logo
          .toggle(!!src && $builder.find("#localform_show_logo").is(":checked"))
          .find("img")
          .attr("src", src);
        settleDesignPreview();
      },
    };

    // Show whatever a picker's hidden input holds: as the thumbnail beside the
    // picker, and wherever that picture belongs. The input is the source of
    // truth, so this serves the media frame, the remove button and a form
    // replaced underneath us alike.
    function showDesignImage($picker) {
      var url = $picker.find('input[type="hidden"]').val() || "";

      $picker
        .find(".localform-design-image-preview")
        .toggle(!!url)
        .find("img")
        .attr("src", url);
      $picker.find(".localform-remove-image").toggle(!!url);

      var paint = painters[$picker.data("image")];
      if (paint) {
        paint(url);
      }
    }

    function showDesignImages() {
      $builder.find(".localform-design-image").each(function () {
        showDesignImage($(this));
      });
    }

    var mediaTitles = {
      background_image: "select_background",
      cover_image: "select_cover",
      logo_image: "select_logo",
    };

    $builder.on("click", ".localform-select-image", function (e) {
      e.preventDefault();
      if (typeof wp === "undefined" || !wp.media) {
        return;
      }

      var $picker = $(this).closest(".localform-design-image");
      var frame = wp.media({
        title:
          localform_admin.strings[mediaTitles[$picker.data("image")]] ||
          "Select Image",
        multiple: false,
        library: { type: "image" },
      });

      frame.on("select", function () {
        $picker
          .find('input[type="hidden"]')
          .val(frame.state().get("selection").first().toJSON().url);
        showDesignImage($picker);
      });

      frame.open();
    });

    $builder.on("click", ".localform-remove-image", function (e) {
      e.preventDefault();

      var $picker = $(this).closest(".localform-design-image");
      $picker.find('input[type="hidden"]').val("");
      showDesignImage($picker);
    });

    // ---------------------------------------------------------------------
    // Live preview of the design settings
    //
    // Two things show a form's styling: the builder canvas on the Questions
    // tab, and the preview iframe standing beside the controls on the Design
    // tab. Both are driven from here, so a control is wired once and lands in
    // whichever of them the person is looking at.
    //
    // The frame is a srcdoc document from this same origin, so its styling
    // can be nudged in place. That matters: the alternative is a round trip
    // to the server for every nudge of a colour picker. The round trip is
    // still there for changes of structure, behind the Refresh button, and
    // the frame is re-rendered whenever the tab is opened - so nothing here
    // has to stay right for longer than the tab is on screen.
    // ---------------------------------------------------------------------

    // The rendered form inside the design preview, or null while the frame is
    // empty, still loading, or on a tab that is not open. Looked up per call
    // rather than cached: every re-render replaces the document this points
    // into.
    function previewForm() {
      var frame = document.querySelector(
        "#localform-design-preview .localform-preview-frame",
      );
      if (!frame) {
        return null;
      }

      var doc = null;
      try {
        doc = frame.contentDocument;
      } catch (e) {
        return null;
      }

      return doc ? doc.querySelector(".localform-wrapper") : null;
    }

    // Set a CSS custom property on both. On the frame it goes on the form
    // wrapper rather than the document: the server writes the form's own
    // scheme to `#localform-<id>`, and a property set further up would lose
    // to it.
    function setDesignProperty(cssVar, value) {
      if ($canvas.length) {
        $canvas[0].style.setProperty(cssVar, value);
      }

      var form = previewForm();
      if (form) {
        form.style.setProperty(cssVar, value);
      }
    }

    // A colour also decides the ones nobody picks - the border, the two
    // quieter text shades, the hover primary. That arithmetic lives on the
    // server (LocalForm\Frontend::derived_colors), and copying it here would
    // be a second version of it to keep in step. So the poke below is the
    // instant half - the colour you are dragging, on screen as you drag it -
    // and a re-render a moment after you stop brings its companions in line
    // from the one place that computes them.
    var settleTimer = null;

    function settleDesignPreview() {
      window.clearTimeout(settleTimer);
      settleTimer = window.setTimeout(function () {
        $(document).trigger("localform:design:settled");
      }, 500);
    }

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
          setDesignProperty(cssVar, $(this).val());
          settleDesignPreview();
        });
    });

    // Live-preview: show/hide the logo when the toggle changes. Switching it
    // on shows nothing when neither this form nor the site has a logo, which
    // is what the frontend does too.
    $builder.find("#localform_show_logo").on("change", function () {
      var shown = this.checked;
      var $logo = $canvas.find(".localform-canvas-logo");

      $logo.toggle(shown && !!$logo.find("img").attr("src"));

      var form = previewForm();
      if (form) {
        $(form).find(".localform-logo").toggle(shown);
      }
    });

    // Live-preview: show/hide the footer when the toggle changes.
    $builder.find("#localform_show_footer").on("change", function () {
      var shown = this.checked;
      $canvas.find(".localform-canvas-footer").toggle(shown);

      var form = previewForm();
      if (form) {
        $(form).find(".localform-footer").toggle(shown);
      }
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

      setDesignProperty("--lf-font", font.stack);

      // The face itself has to be in whichever document is about to ask for
      // it - this one for the canvas, the frame's own for the preview.
      var form = previewForm();
      var documents = [document];
      if (form && form.ownerDocument) {
        documents.push(form.ownerDocument);
      }

      if (!font.css_url) {
        return;
      }

      documents.forEach(function (doc) {
        if (doc.querySelector('link[href="' + font.css_url + '"]')) {
          return;
        }

        var link = doc.createElement("link");
        link.rel = "stylesheet";
        link.href = font.css_url;
        doc.head.appendChild(link);
      });
    });

    // A preset fills in the controls and is then out of the way - it is not
    // stored, and nothing below is locked to it afterwards. Values are applied
    // by setting each control and firing its own change event, so every
    // live-preview handler already wired up here runs exactly as it would for
    // a person moving that control by hand. Nothing about a preset needs to
    // know what those handlers do.
    $builder.on("click", ".localform-design-preset", function () {
      var values = $(this).data("preset") || {};

      Object.keys(values).forEach(function (setting) {
        var $control = $builder.find(
          '[name="style_settings[' + setting + ']"]',
        );
        if (!$control.length) {
          return;
        }

        // A radio group is several controls and a checkbox is a state, so
        // neither takes a value the way a colour input or a select does.
        // No preset ships one today; getting it right here is what stops the
        // first one that does from silently rewriting a name attribute.
        if ($control.is(":radio")) {
          $control
            .filter('[value="' + values[setting] + '"]')
            .prop("checked", true)
            .trigger("change");
          return;
        }

        if ($control.is(":checkbox")) {
          $control.prop("checked", !!values[setting]).trigger("change");
          return;
        }

        $control.val(values[setting]).trigger("input").trigger("change");
      });
    });

    // Shape and layout are the server's to compute - a corner style is a pair
    // of radii, a layout is a handful of properties turned off together - and
    // the builder canvas deliberately does not carry them, because the
    // builder's own controls inside it are drawn with the same properties.
    // So these settle straight into a re-render rather than being poked at the
    // frame, and the preview is where their effect is seen.
    $builder
      .find("[data-design-shape], input[name='style_settings[layout]']")
      .on("change", settleDesignPreview);

    // Live-preview: sync font size, which is a class rather than a property.
    $builder.find("#localform_font_size").on("change", function () {
      var size = $(this).val();
      var sizeClass = size !== "md" ? "localform-font-" + size : "";

      $canvas.removeClass("localform-font-sm localform-font-lg");
      if (sizeClass) {
        $canvas.addClass(sizeClass);
      }

      var form = previewForm();
      if (form) {
        $(form).removeClass("localform-font-sm localform-font-lg");
        if (sizeClass) {
          $(form).addClass(sizeClass);
        }
      }
    });

    // Status toggle in the top bar.
    var $statusInput = $builder.find("#localform_status_input");
    var $statusToggle = $builder.find("#localform-status-toggle");

    function setStatus(status) {
      var next = status === "publish" ? "publish" : "draft";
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
    }

    $statusToggle.on("click", function () {
      setStatus($statusInput.val() === "publish" ? "draft" : "publish");
    });

    // Share panel: the form's link, its QR code and the embed shortcode.
    var $shareBtn = $builder.find("#localform-share-btn");
    var $sharePanel = $builder.find("#localform-share-panel");

    $shareBtn.on("click", function (e) {
      e.stopPropagation();
      var opening = $sharePanel.prop("hidden");
      $sharePanel.prop("hidden", !opening);
      $shareBtn
        .toggleClass("is-active", opening)
        .attr("aria-expanded", opening);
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

    // Delegated from the builder rather than the panel: the same copy button
    // appears in the first-save notice, which sits outside the panel.
    $builder.on("click", ".localform-share-copy", function () {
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
      // Delegated, so rows rendered by PHP, added here, or swapped in by a
      // later render all behave the same without being bound one by one.
      $customFieldsList.on(
        "click",
        ".localform-remove-custom-field",
        function () {
          $(this).closest(".localform-custom-field-row").remove();
        },
      );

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
        $row.find("input").first().focus();
      });
    }

    // Tags: pill/chip input backed by hidden tags[] inputs.
    var $tagsField = $builder.find(".localform-tags-field");
    if ($tagsField.length) {
      var $tagsList = $tagsField.find(".localform-tags-list");
      var $tagsInput = $tagsField.find(".localform-tags-input");

      // Delegated: pills come from PHP, from typing, or from a later render.
      $tagsList.on("click", ".localform-tag-remove", function () {
        $(this).closest(".localform-tag-pill").remove();
      });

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
        $tagsList.append(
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
      }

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

    // ------------------------------------------------------------------
    // Applying a form that changed underneath the builder
    //
    // Something outside this screen can write to the form being edited -
    // Pro's assistant does. Rather than reload, that add-on renders the
    // builder again server-side and hands the markup here, and the open
    // builder catches up in place: questions swapped and rebound, every
    // other control set to what the server now says, live previews and
    // add-on panels refreshed. Nothing about a form is described twice -
    // the incoming markup is the same PHP that drew this screen.
    // ------------------------------------------------------------------

    function controlValue(control) {
      if (control.type === "checkbox" || control.type === "radio") {
        return control.checked ? control.value || "1" : "";
      }
      return control.value;
    }

    // Named controls under a node, as name -> value. Repeated names (a
    // field's options, tags) join into one value, so a list that gained or
    // lost an entry reads as a change.
    function controlValues(node) {
      var values = {};

      $(node)
        .find("[name]")
        .each(function () {
          var value = controlValue(this);
          values[this.name] = Object.prototype.hasOwnProperty.call(
            values,
            this.name,
          )
            ? values[this.name] + "\u0000" + value
            : value;
        });

      return values;
    }

    // Whether the incoming card says anything different from the one on
    // screen. Only names the incoming card carries are compared, so the
    // panels add-ons append to a card (conditions, prefill) never count as
    // a change - they are not in the server's markup to begin with.
    function cardChanged($live, freshCard) {
      if (!$live.length) {
        return true;
      }

      var live = controlValues($live);
      var fresh = controlValues(freshCard);

      return Object.keys(fresh).some(function (name) {
        return fresh[name] !== live[name];
      });
    }

    function replaceFields(freshList) {
      var changed = [];

      $fieldList.find(".localform-field-card").removeClass("is-updated");

      var cards = Array.prototype.map.call(
        freshList.querySelectorAll(".localform-field-card"),
        function (freshCard) {
          var id = freshCard.getAttribute("data-field-id");
          return {
            node: freshCard,
            changed: cardChanged(
              $fieldList.find(
                '.localform-field-card[data-field-id="' + id + '"]',
              ),
              freshCard,
            ),
          };
        },
      );

      $fieldList.empty();

      // One at a time: add-ons watch this list for added cards to hang
      // their own controls off, and a card has to arrive as its own node
      // for that to fire.
      cards.forEach(function (card) {
        var $card = $(document.importNode(card.node, true));
        $fieldList.append($card);
        bindFieldCard($card);

        if (card.changed) {
          $card.addClass("is-updated");
          changed.push($card);
        }
      });

      if ($fieldList.sortable) {
        $fieldList.sortable("refresh");
      }

      return changed;
    }

    // Containers whose rows come from PHP and whose handlers are delegated,
    // so their contents can be swapped wholesale. An add-on that renders a
    // repeater into the builder adds its own selector to this list.
    var liveRegions = [".localform-tags-list", ".localform-custom-fields-list"];

    function replaceRegions($fresh) {
      liveRegions.forEach(function (selector) {
        var $freshRegion = $fresh.find(selector);
        var $liveRegion = $builder.find(selector);

        if ($freshRegion.length && $liveRegion.length) {
          $liveRegion.html($freshRegion.html());
        }
      });
    }

    // Everything else the form posts: matched by name, or by id for the few
    // controls that carry no name (the top-bar title mirror). Whatever sits
    // inside the questions or a replaced repeater is skipped - it arrived
    // with the markup - and so is a name that is not unique, which could not
    // be matched up with confidence anyway.
    function syncControls($fresh) {
      var replaced = [".localform-fields-list"].concat(liveRegions).join(",");

      $fresh.find("input, select, textarea").each(function () {
        var fresh = this;

        if ($(fresh).closest(replaced).length) {
          return;
        }

        var $live = fresh.name
          ? $builder.find('[name="' + fresh.name + '"]')
          : fresh.id
            ? $builder.find("#" + fresh.id)
            : $();

        if ($live.length !== 1) {
          return;
        }

        if (fresh.type === "checkbox" || fresh.type === "radio") {
          if ($live[0].checked === fresh.checked) {
            return;
          }
          $live[0].checked = fresh.checked;
        } else {
          if ($live.val() === fresh.value) {
            return;
          }
          $live.val(fresh.value);
        }

        // Change only, never input: the live previews listen for it, while
        // the auto-slug and auto-field-name listen for input and would
        // derive over the values the server has just given us.
        $live.trigger("change");
      });
    }

    function apply(html) {
      var $fresh = $(
        new DOMParser().parseFromString(html, "text/html").body,
      ).find(".localform-edit-page form");

      if (!$fresh.length) {
        return null;
      }

      var freshList = $fresh.find(".localform-fields-list")[0];
      var changed = freshList ? replaceFields(freshList) : [];

      replaceRegions($fresh);
      syncControls($fresh);
      setStatus($statusInput.val());
      showDesignImages();

      if (changed.length && changed[0][0].scrollIntoView) {
        changed[0][0].scrollIntoView({ block: "center", behavior: "smooth" });
      }

      $(document).trigger("localform:builder-applied");

      return changed.length;
    }

    // Shut while something else is writing the form on screen.
    //
    // What apply() brings in is what was saved, so an edit made while a save
    // is on its way in is replaced without being asked about - and silently,
    // which is the part worth preventing. Nothing here can be typed into for
    // as long as it cannot be trusted to survive.
    //
    // inert rather than disabled controls: a disabled control posts no value,
    // so a save taken the moment the lock came off would drop half the form.
    // inert also takes the keyboard out of the builder, which a veil over the
    // top of it does not.
    var $lock = null;

    function lock(on, label) {
      var $form = $builder.find("form").first();

      if (!on) {
        if ($lock) {
          $lock.remove();
          $lock = null;
        }

        $form.removeAttr("inert").removeAttr("aria-busy");
        return;
      }

      if (!$lock) {
        $lock = $(
          '<div class="localform-builder-lock" aria-hidden="true">' +
            '<p class="localform-builder-lock-note"></p>' +
            "</div>",
        );
        $builder.append($lock);
        $form.attr({ inert: "", "aria-busy": "true" });
      }

      $lock.find(".localform-builder-lock-note").text(label || "");
    }

    // The builder's own handle, for an add-on that changes the form this
    // screen is editing. See docs.localform.dev/developer/hooks.
    window.localformBuilder = {
      apply: apply,
      lock: lock,
      regions: liveRegions,
      setStatus: setStatus,
    };
  });
})(jQuery);
