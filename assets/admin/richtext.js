/**
 * A small rich-text editor for the builder's multi-line text fields.
 *
 * Every field it enhances stays a plain <textarea> in the DOM - hidden, but
 * still named and still posting - so nothing about how the form saves, how
 * PHP sanitizes it (wp_kses_post), or how localformBuilder.apply() matches
 * controls by name has to change. The contenteditable is a view on top of it,
 * written back on every edit. With JS off, or if this file fails to load, the
 * textarea is simply visible again and the field keeps working.
 *
 * Not TinyMCE: the builder adds, duplicates, drags and wholesale-replaces
 * field rows, and a TinyMCE instance does not survive its iframe being moved
 * in the DOM. Re-initialising one per row on every reorder is more machinery
 * than these fields are worth - they take a sentence with a link in it, not a
 * blog post.
 */
(function () {
  "use strict";

  var strings =
    (window.localform_richtext && window.localform_richtext.strings) || {};

  function label(key, fallback) {
    return strings[key] || fallback;
  }

  // document.execCommand is deprecated and unreplaced: contenteditable has no
  // other cross-browser way to toggle bold, make a list, or wrap a selection
  // in a link. Every browser still ships it.
  var COMMANDS = [
    { command: "bold", icon: "editor-bold", key: "bold", fallback: "Bold" },
    {
      command: "italic",
      icon: "editor-italic",
      key: "italic",
      fallback: "Italic",
    },
    { command: "link", icon: "admin-links", key: "link", fallback: "Link" },
    {
      command: "insertUnorderedList",
      icon: "editor-ul",
      key: "bullet_list",
      fallback: "Bulleted list",
    },
    {
      command: "insertOrderedList",
      icon: "editor-ol",
      key: "numbered_list",
      fallback: "Numbered list",
    },
    {
      command: "removeFormat",
      icon: "editor-removeformatting",
      key: "clear_formatting",
      fallback: "Clear formatting",
    },
  ];

  /**
   * What the textarea should hold for the editor's current content.
   *
   * An "empty" contenteditable is rarely an empty string - browsers leave a
   * stray <br> or an empty paragraph behind once the last character goes -
   * and storing that would make `! empty( $form->description )` true for a
   * description nobody wrote.
   */
  function serialize(editor) {
    var html = editor.innerHTML
      .replace(/<br\s*\/?>/gi, "")
      .replace(/&nbsp;/gi, " ");

    if ("" === html.replace(/<[^>]*>/g, "").trim()) {
      return "";
    }

    return editor.innerHTML;
  }

  function button(def) {
    var el = document.createElement("button");
    var text = label(def.key, def.fallback);

    el.type = "button";
    el.className = "localform-richtext-btn";
    el.dataset.command = def.command;
    el.title = text;
    el.setAttribute("aria-label", text);
    el.setAttribute("aria-pressed", "false");
    el.innerHTML =
      '<span class="dashicons dashicons-' +
      def.icon +
      '" aria-hidden="true"></span>';

    return el;
  }

  function attach(textarea) {
    if (textarea.dataset.richtextReady) {
      return;
    }
    textarea.dataset.richtextReady = "1";

    var wrap = document.createElement("div");
    wrap.className = "localform-richtext";
    if ("minimal" === textarea.dataset.richtext) {
      wrap.classList.add("is-minimal");
    }

    var toolbar = document.createElement("div");
    toolbar.className = "localform-richtext-toolbar";
    toolbar.setAttribute("role", "toolbar");
    toolbar.setAttribute("aria-label", label("toolbar", "Formatting"));

    COMMANDS.forEach(function (def) {
      toolbar.appendChild(button(def));
    });

    var editor = document.createElement("div");
    editor.className = "localform-richtext-editor";
    editor.contentEditable = "true";
    editor.setAttribute("role", "textbox");
    editor.setAttribute("aria-multiline", "true");
    editor.innerHTML = textarea.value;

    if (textarea.placeholder) {
      editor.dataset.placeholder = textarea.placeholder;
      editor.setAttribute("aria-label", textarea.placeholder);
    }
    if (textarea.id) {
      // The <label for> points at the textarea, which is now hidden; move
      // the association onto the thing that actually takes the caret.
      var labelled = document.querySelector('label[for="' + textarea.id + '"]');
      if (labelled) {
        editor.id = textarea.id + "_richtext";
        labelled.setAttribute("for", editor.id);
      }
    }

    textarea.classList.add("localform-richtext-source");
    textarea.parentNode.insertBefore(wrap, textarea);
    wrap.appendChild(toolbar);
    wrap.appendChild(editor);
    wrap.appendChild(textarea);

    var linkBar = buildLinkBar(wrap, editor, sync);

    function sync() {
      var value = serialize(editor);

      if (textarea.value === value) {
        return;
      }

      textarea.value = value;
      // input, not change: the builder's autosave listens for input the
      // way it does on every other control in the form.
      textarea.dispatchEvent(new Event("input", { bubbles: true }));
    }

    function refreshState() {
      toolbar
        .querySelectorAll(".localform-richtext-btn")
        .forEach(function (btn) {
          var command = btn.dataset.command;

          if ("link" === command || "removeFormat" === command) {
            return;
          }

          var active = false;
          try {
            active = document.queryCommandState(command);
          } catch (e) {
            active = false;
          }

          btn.setAttribute("aria-pressed", active ? "true" : "false");
          btn.classList.toggle("is-active", active);
        });
    }

    // mousedown, not click: the caret has to stay where it is, and clicking
    // a button would otherwise take the selection out of the editor first.
    toolbar.addEventListener("mousedown", function (event) {
      var btn = event.target.closest(".localform-richtext-btn");
      if (!btn) {
        return;
      }

      event.preventDefault();

      if ("link" === btn.dataset.command) {
        linkBar.open();
        return;
      }

      editor.focus();
      document.execCommand(btn.dataset.command, false, null);
      sync();
      refreshState();
    });

    editor.addEventListener("input", function () {
      sync();
      refreshState();
    });

    editor.addEventListener("keyup", refreshState);
    editor.addEventListener("mouseup", refreshState);

    editor.addEventListener("focus", function () {
      wrap.classList.add("is-focused");
      refreshState();
    });

    editor.addEventListener("blur", function () {
      // Only once the focus has actually left the widget - the link bar
      // and the toolbar buttons are part of it.
      window.setTimeout(function () {
        if (!wrap.contains(document.activeElement)) {
          wrap.classList.remove("is-focused");
          linkBar.close();
        }
      }, 0);
      sync();
    });

    // Paste and drop as plain text. Whatever wp_kses_post would keep of a
    // paste out of Word is worse than the words on their own, and this is
    // the one place where the mess is cheap to refuse.
    ["paste", "drop"].forEach(function (type) {
      editor.addEventListener(type, function (event) {
        var data = event.clipboardData || event.dataTransfer;
        if (!data) {
          return;
        }

        event.preventDefault();
        document.execCommand("insertText", false, data.getData("text/plain"));
        sync();
      });
    });

    // The server has just written a new value into the textarea - a save
    // coming back through localformBuilder.apply(), or an add-on setting
    // one. syncControls() triggers change for exactly this.
    textarea.addEventListener("change", function () {
      if (serialize(editor) !== textarea.value) {
        editor.innerHTML = textarea.value;
      }
    });
  }

  /**
   * The link row: an URL field that appears under the toolbar, rather than a
   * window.prompt(). Opening it moves the focus out of the editor, so the
   * selection to wrap is saved first and restored before createLink runs.
   */
  function buildLinkBar(wrap, editor, sync) {
    var bar = document.createElement("div");
    bar.className = "localform-richtext-linkbar";
    bar.hidden = true;

    var input = document.createElement("input");
    input.type = "url";
    input.className = "localform-richtext-linkinput";
    input.placeholder = label("link_placeholder", "https://example.com");
    input.setAttribute("aria-label", label("link_url", "Link URL"));

    var apply = document.createElement("button");
    apply.type = "button";
    apply.className = "button button-small";
    apply.textContent = label("link_apply", "Apply");

    var remove = document.createElement("button");
    remove.type = "button";
    remove.className = "button button-small button-link-delete";
    remove.textContent = label("link_remove", "Remove");

    bar.appendChild(input);
    bar.appendChild(apply);
    bar.appendChild(remove);
    wrap.appendChild(bar);

    var saved = null;

    function saveRange() {
      var selection = window.getSelection();

      if (
        selection &&
        selection.rangeCount &&
        editor.contains(selection.anchorNode)
      ) {
        saved = selection.getRangeAt(0).cloneRange();
      }
    }

    function restoreRange() {
      if (!saved) {
        return false;
      }

      var selection = window.getSelection();
      selection.removeAllRanges();
      selection.addRange(saved);

      return true;
    }

    function currentHref() {
      var node = window.getSelection().anchorNode;

      while (node && node !== editor) {
        if ("A" === node.nodeName) {
          return node.getAttribute("href") || "";
        }
        node = node.parentNode;
      }

      return "";
    }

    function run(command, value) {
      editor.focus();
      if (!restoreRange()) {
        return;
      }

      document.execCommand(command, false, value);
      sync();
      close();
    }

    function open() {
      saveRange();
      input.value = currentHref();
      bar.hidden = false;
      input.focus();
      input.select();
    }

    function close() {
      bar.hidden = true;
      saved = null;
    }

    apply.addEventListener("click", function () {
      var url = input.value.trim();

      if ("" === url) {
        run("unlink");
        return;
      }

      // A bare domain typed into an URL field means http(s), not a path
      // relative to whatever page the form ends up on.
      if (!/^([a-z][a-z0-9+.-]*:|\/|#)/i.test(url)) {
        url = "https://" + url;
      }

      // Anything with a scheme of its own has to be one of these.
      // wp_kses_post() refuses javascript: on save either way, so this is not
      // what keeps it out of the database - it keeps it from being live in the
      // editor in the meantime, and says no while the address is still on
      // screen to correct.
      if (
        /^[a-z][a-z0-9+.-]*:/i.test(url) &&
        !/^(https?|mailto|tel):/i.test(url)
      ) {
        input.setCustomValidity(
          label(
            "link_scheme",
            "Links can only point at http, https, mailto or tel addresses.",
          ),
        );
        input.reportValidity();
        return;
      }

      input.setCustomValidity("");

      run("createLink", url);
    });

    remove.addEventListener("click", function () {
      run("unlink");
    });

    input.addEventListener("keydown", function (event) {
      if ("Enter" === event.key) {
        event.preventDefault();
        apply.click();
      } else if ("Escape" === event.key) {
        event.preventDefault();
        editor.focus();
        close();
      }
    });

    return { open: open, close: close };
  }

  function refresh(root) {
    (root || document)
      .querySelectorAll("textarea[data-richtext]")
      .forEach(attach);
  }

  function init() {
    // <p> rather than <div> for a new paragraph, so what the editor writes
    // is what wpautop would have made of the same text typed in plain.
    try {
      document.execCommand("defaultParagraphSeparator", false, "p");
    } catch (e) {
      // Not supported here; the browser's own separator will do.
    }

    refresh();

    // Field rows are added, duplicated and replaced wholesale by the
    // builder and by add-ons. Watching for them costs one observer and
    // saves every one of those call sites having to know about this file.
    if (window.MutationObserver && document.body) {
      new window.MutationObserver(function (mutations) {
        mutations.forEach(function (mutation) {
          Array.prototype.forEach.call(mutation.addedNodes, function (node) {
            if (1 !== node.nodeType) {
              return;
            }

            if ("TEXTAREA" === node.nodeName && node.dataset.richtext) {
              attach(node);
            } else {
              refresh(node);
            }
          });
        });
      }).observe(document.body, { childList: true, subtree: true });
    }
  }

  window.localformRichText = { attach: attach, refresh: refresh };

  if ("loading" === document.readyState) {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
