/**
 * Diagram view - a read-only flow overview of the form being edited.
 *
 * The model is read from the builder DOM, not from the saved form, so the
 * diagram always reflects unsaved edits. Add-ons extend it by listening for
 * the `localform:diagram:render` event on `document`; the handler receives a
 * context object with the collected steps/fields, their diagram nodes, and a
 * `connect()` helper for drawing an arrow between two nodes.
 * See docs.localform.dev/developer/hooks.
 */
(function ($) {
  "use strict";

  $(function () {
    var $builder = $(".localform-edit-page");
    if (!$builder.length) {
      return;
    }

    var $diagram = $builder.find("#localform-diagram");
    var $toggle = $builder.find("#localform-diagram-btn");
    if (!$diagram.length || !$toggle.length) {
      return;
    }

    var $fieldList = $builder.find(".localform-fields-list");
    var $canvas = $builder.find("#localform-builder-canvas");
    var $flow = $diagram.find(".localform-diagram-flow");
    var strings =
      (window.localform_admin && window.localform_admin.strings) || {};

    var SVG_NS = "http://www.w3.org/2000/svg";
    // Left margin the flow reserves for condition arrows; lanes are stacked
    // inside it so overlapping edges stay distinguishable.
    var GUTTER = 30;
    var LANES = 4;

    var overlay = null;
    var edges = [];
    var isOpen = false;

    function s(key, fallback) {
      return strings[key] || fallback;
    }

    function escapeHtml(text) {
      var div = document.createElement("div");
      div.textContent = text === null || text === undefined ? "" : text;
      return div.innerHTML;
    }

    // ---------------------------------------------------------------------
    // Model - collected from the builder cards.
    // ---------------------------------------------------------------------

    function cardType($card) {
      return $card.find(".localform-field-type-select").val() || "text";
    }

    function cardLabel($card) {
      return ($card.find(".localform-field-label-input").val() || "").trim();
    }

    function fieldModel($card, stepIndex) {
      var type = cardType($card);
      // Reuse the icon the builder's enhanced type picker already renders, so
      // the diagram never carries its own copy of the type-to-icon map.
      var icon = $card.find(".localform-type-trigger .dashicons").first();

      return {
        id: $card.attr("data-field-id"),
        name: ($card.find(".localform-field-name-input").val() || "").trim(),
        label: cardLabel($card),
        type: type,
        typeLabel: $card
          .find(".localform-field-type-select option:selected")
          .text(),
        iconClass: icon.length
          ? icon.attr("class")
          : "dashicons dashicons-admin-generic",
        isStatic: $card.hasClass("is-static-block"),
        required: $card.find('input[name$="[required]"]').is(":checked"),
        stepIndex: stepIndex,
        card: $card[0],
        node: null,
        meta: null,
      };
    }

    // A Section field starts a new step; everything before the first one
    // belongs to an implicit opening step, which is dropped when empty.
    function collect() {
      var steps = [];
      var current = null;

      function openStep(title, isImplicit, cardEl) {
        current = {
          index: steps.length,
          title: title,
          isImplicit: isImplicit,
          card: cardEl || null,
          fields: [],
          node: null,
        };
        steps.push(current);
      }

      $fieldList.find(".localform-field-card").each(function () {
        var $card = $(this);

        if (cardType($card) === "section") {
          openStep(cardLabel($card), false, this);
          return;
        }

        if (!current) {
          openStep("", true, null);
        }
        current.fields.push(fieldModel($card, current.index));
      });

      return steps;
    }

    // ---------------------------------------------------------------------
    // Rendering
    // ---------------------------------------------------------------------

    function questionCount(step) {
      var count = 0;
      step.fields.forEach(function (field) {
        if (!field.isStatic) {
          count += 1;
        }
      });
      return count;
    }

    function countLabel(count) {
      if (count === 1) {
        return s("diagram_one_question", "1 question");
      }
      return s("diagram_n_questions", "%d questions").replace(
        "%d",
        String(count),
      );
    }

    function stepTitle(step) {
      if (step.isImplicit) {
        return s("diagram_start", "Start");
      }
      return step.title || s("diagram_untitled_section", "Untitled section");
    }

    function nodeHtml(field) {
      var label = field.label || s("diagram_untitled", "Untitled question");

      return (
        '<li class="localform-diagram-node' +
        (field.isStatic ? " is-static" : "") +
        '" data-field-id="' +
        escapeHtml(field.id) +
        '">' +
        '<button type="button" class="localform-diagram-node-open" title="' +
        escapeHtml(s("diagram_open_question", "Open in the builder")) +
        '">' +
        '<span class="' +
        escapeHtml(field.iconClass) +
        ' localform-diagram-node-icon"></span>' +
        '<span class="localform-diagram-node-text">' +
        '<span class="localform-diagram-node-label">' +
        escapeHtml(label) +
        "</span>" +
        (field.name
          ? '<span class="localform-diagram-node-name">' +
            escapeHtml(field.name) +
            "</span>"
          : "") +
        "</span>" +
        '<span class="localform-diagram-node-type">' +
        escapeHtml(field.typeLabel || field.type) +
        "</span>" +
        (field.required
          ? '<span class="localform-diagram-node-required">' +
            escapeHtml(s("required", "Required")) +
            "</span>"
          : "") +
        "</button>" +
        '<div class="localform-diagram-node-meta"></div>' +
        "</li>"
      );
    }

    function renderStep(step, total) {
      var $step = $(
        '<section class="localform-diagram-step">' +
          '<header class="localform-diagram-step-header">' +
          '<span class="localform-diagram-step-index">' +
          (step.index + 1) +
          "</span>" +
          '<span class="localform-diagram-step-title">' +
          escapeHtml(stepTitle(step)) +
          "</span>" +
          '<span class="localform-diagram-step-count">' +
          escapeHtml(countLabel(questionCount(step))) +
          "</span>" +
          "</header>" +
          '<ul class="localform-diagram-nodes"></ul>' +
          "</section>",
      );

      // A single step means the form has no sections at all - the step
      // chrome would only add noise, so drop the header.
      if (total === 1 && step.isImplicit) {
        $step.addClass("is-single").find(".localform-diagram-step-header").remove();
      }

      var $nodes = $step.find(".localform-diagram-nodes");

      if (!step.fields.length) {
        $nodes.append(
          '<li class="localform-diagram-step-empty">' +
            escapeHtml(s("diagram_empty_section", "No questions yet.")) +
            "</li>",
        );
      }

      step.fields.forEach(function (field) {
        var $node = $(nodeHtml(field));
        field.node = $node[0];
        field.meta = $node.find(".localform-diagram-node-meta")[0];
        $nodes.append($node);
      });

      step.node = $step[0];
      return $step;
    }

    function createOverlay() {
      var svg = document.createElementNS(SVG_NS, "svg");
      svg.setAttribute("class", "localform-diagram-edges");
      svg.setAttribute("aria-hidden", "true");

      var defs = document.createElementNS(SVG_NS, "defs");
      var marker = document.createElementNS(SVG_NS, "marker");
      marker.setAttribute("id", "localform-diagram-arrow");
      marker.setAttribute("viewBox", "0 0 8 8");
      marker.setAttribute("refX", "7");
      marker.setAttribute("refY", "4");
      marker.setAttribute("markerWidth", "6");
      marker.setAttribute("markerHeight", "6");
      marker.setAttribute("orient", "auto-start-reverse");

      var head = document.createElementNS(SVG_NS, "path");
      head.setAttribute("d", "M0 1 L7 4 L0 7 z");
      head.setAttribute("class", "localform-diagram-arrowhead");
      marker.appendChild(head);
      defs.appendChild(marker);
      svg.appendChild(defs);

      return svg;
    }

    function connect(fromNode, toNode, options) {
      if (!fromNode || !toNode || fromNode === toNode) {
        return;
      }
      edges.push({
        from: fromNode,
        to: toNode,
        className: (options && options.className) || "",
      });
    }

    // Edges are absolute geometry, so they can only be measured once the
    // diagram is on screen - always call this after the panel is visible.
    function drawEdges() {
      if (!overlay || !isOpen) {
        return;
      }

      var flowEl = $flow[0];
      var base = flowEl.getBoundingClientRect();

      overlay.setAttribute("width", String(flowEl.offsetWidth));
      overlay.setAttribute("height", String(flowEl.offsetHeight));

      $(overlay).find("path.localform-diagram-edge").remove();

      edges.forEach(function (edge, index) {
        var from = edge.from.getBoundingClientRect();
        var to = edge.to.getBoundingClientRect();

        var x1 = from.left - base.left;
        var y1 = from.top - base.top + from.height / 2;
        var x2 = to.left - base.left;
        var y2 = to.top - base.top + to.height / 2;
        var lane = Math.max(4, GUTTER - (index % LANES) * 7);

        var path = document.createElementNS(SVG_NS, "path");
        path.setAttribute(
          "d",
          "M" +
            x1 +
            " " +
            y1 +
            " C" +
            lane +
            " " +
            y1 +
            ", " +
            lane +
            " " +
            y2 +
            ", " +
            (x2 - 5) +
            " " +
            y2,
        );
        path.setAttribute(
          "class",
          "localform-diagram-edge" + (edge.className ? " " + edge.className : ""),
        );
        path.setAttribute("marker-end", "url(#localform-diagram-arrow)");
        overlay.appendChild(path);
      });
    }

    function render() {
      var steps = collect();

      edges = [];
      overlay = null;
      $flow.empty();

      if (!steps.length) {
        $flow.append(
          '<p class="localform-diagram-empty">' +
            escapeHtml(
              s(
                "diagram_empty",
                "Add a question to see the diagram of your form.",
              ),
            ) +
            "</p>",
        );
        return;
      }

      steps.forEach(function (step, index) {
        if (index > 0) {
          $flow.append(
            '<div class="localform-diagram-connector" aria-hidden="true"><span class="dashicons dashicons-arrow-down-alt2"></span></div>',
          );
        }
        $flow.append(renderStep(step, steps.length));
      });

      overlay = createOverlay();
      $flow.append(overlay);

      var fields = [];
      var byName = {};
      steps.forEach(function (step) {
        step.fields.forEach(function (field) {
          fields.push(field);
          if (field.name) {
            byName[field.name] = field;
          }
        });
      });

      $(document).trigger("localform:diagram:render", [
        {
          root: $diagram[0],
          steps: steps,
          fields: fields,
          byName: byName,
          connect: connect,
          redraw: drawEdges,
        },
      ]);

      drawEdges();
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
      $diagram.prop("hidden", !open);
      $toggle
        .toggleClass("is-active", open)
        .attr("aria-pressed", open ? "true" : "false");

      if (!open) {
        syncCanvas();
        return;
      }

      // The diagram lives in the Questions panel; measuring it needs that
      // panel visible.
      $builder
        .find('.localform-builder-tab[data-tab="questions"]')
        .not(".is-active")
        .trigger("click");

      // Tells the other full-canvas views - the preview, and anything an
      // add-on has added - to stand down, since they share the canvas slot.
      $(document).trigger("localform:view:open", ["diagram"]);
      syncCanvas();

      render();
    }

    $toggle.on("click", function () {
      setOpen($diagram.prop("hidden"));
    });

    $(document).on("localform:view:open.ffDiagram", function (e, view) {
      if (view !== "diagram" && isOpen) {
        setOpen(false);
      }
    });

    $(document).on("keydown.ffDiagram", function (e) {
      if (e.key === "Escape" && isOpen) {
        setOpen(false);
        $toggle.focus();
      }
    });

    // Jumping from a node back to the question it stands for is the point of
    // the overview - close the diagram and put the card in edit position.
    $flow.on("click", ".localform-diagram-node-open", function () {
      var fieldId = $(this)
        .closest(".localform-diagram-node")
        .attr("data-field-id");
      var $card = $fieldList.find(
        '.localform-field-card[data-field-id="' + fieldId + '"]',
      );

      setOpen(false);

      if (!$card.length) {
        return;
      }

      $fieldList.find(".localform-field-card.is-active").removeClass("is-active");
      $card.addClass("is-active");
      $card[0].scrollIntoView({ block: "center", behavior: "smooth" });
      $card.find(".localform-field-label-input").focus();
    });

    var resizeTimer = null;
    $(window).on("resize.ffDiagram", function () {
      if (!isOpen) {
        return;
      }
      clearTimeout(resizeTimer);
      resizeTimer = setTimeout(drawEdges, 100);
    });
  });
})(jQuery);
