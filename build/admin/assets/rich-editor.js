/**
 * Міні-редактор тексту (Rich Text) для конструктора блоків адмін-панелі.
 * Інкапсулює роботу з contenteditable, виділенням, H2/P, списками, посиланнями та очищенням форматування.
 *
 * Експортує глобальний об'єкт window.VspRichEditor.
 */
(function () {
  "use strict";

  function findAncestorTag(root, node, tagNames) {
    const upper = tagNames.map((t) => t.toUpperCase());
    let cur = node && node.nodeType === 3 ? node.parentNode : node;
    while (cur && cur !== root) {
      if (cur.nodeType === 1 && upper.includes(cur.tagName)) {
        return cur;
      }
      cur = cur.parentNode;
    }
    return null;
  }

  function ensureSelectionInEditor(ed) {
    try {
      document.execCommand("defaultParagraphSeparator", false, "p");
    } catch (_) {}

    const sel = window.getSelection();
    if (sel && sel.rangeCount > 0 && ed.contains(sel.anchorNode) && ed.contains(sel.focusNode)) {
      return sel.getRangeAt(0);
    }

    ed.focus();
    if (ed.childNodes.length === 0) {
      const p = document.createElement("p");
      p.innerHTML = "<br>";
      ed.appendChild(p);
    }
    const r = document.createRange();
    r.selectNodeContents(ed);
    r.collapse(false);
    if (sel) {
      sel.removeAllRanges();
      sel.addRange(r);
    }
    return r;
  }

  function saveSelectionOffsets(ed) {
    const sel = window.getSelection();
    if (!sel || sel.rangeCount === 0 || !ed.contains(sel.anchorNode)) {
      return null;
    }
    const range = sel.getRangeAt(0);

    // Якщо курсор стоїть у порожньому блоці без текстових вузлів
    const blockEl = findAncestorTag(ed, range.startContainer, ["P", "H2", "H3", "DIV", "LI", "BLOCKQUOTE"]);
    const preRange = document.createRange();
    preRange.selectNodeContents(ed);
    preRange.setEnd(range.startContainer, range.startOffset);
    const start = preRange.toString().length;

    const endRange = document.createRange();
    endRange.selectNodeContents(ed);
    endRange.setEnd(range.endContainer, range.endOffset);
    const end = endRange.toString().length;

    let emptyBlockIndex = -1;
    if (range.collapsed && blockEl && blockEl.textContent === "") {
      emptyBlockIndex = Array.from(ed.children).indexOf(blockEl);
    }

    return { start, end, collapsed: range.collapsed, emptyBlockIndex };
  }

  function restoreSelectionOffsets(ed, saved) {
    if (!saved) return;
    const sel = window.getSelection();
    if (!sel) return;

    if (saved.emptyBlockIndex >= 0 && ed.children[saved.emptyBlockIndex]) {
      const target = ed.children[saved.emptyBlockIndex];
      const r = document.createRange();
      r.setStart(target, 0);
      r.collapse(true);
      sel.removeAllRanges();
      sel.addRange(r);
      return;
    }

    const walker = document.createTreeWalker(ed, NodeFilter.SHOW_TEXT, null);
    let charCount = 0;
    let startNode = null;
    let startOffset = 0;
    let endNode = null;
    let endOffset = 0;
    let lastTextNode = null;

    let node;
    while ((node = walker.nextNode())) {
      lastTextNode = node;
      const len = node.nodeValue.length;
      // Для незгорнутого виділення використовуємо строге `<`, щоб виділення з початку 2-го рядка не чіпляло кінець 1-го
      const startFits = saved.collapsed
        ? saved.start <= charCount + len
        : saved.start < charCount + len;
      if (!startNode && startFits) {
        startNode = node;
        startOffset = Math.max(0, saved.start - charCount);
      }
      if (!endNode && saved.end <= charCount + len) {
        endNode = node;
        endOffset = Math.max(0, saved.end - charCount);
        break;
      }
      charCount += len;
    }

    const r = document.createRange();
    if (startNode && endNode) {
      r.setStart(startNode, startOffset);
      r.setEnd(endNode, endOffset);
    } else if (lastTextNode) {
      r.setStart(lastTextNode, lastTextNode.nodeValue.length);
      r.collapse(true);
    } else if (ed.firstChild) {
      r.setStart(ed.firstChild, 0);
      r.collapse(true);
    } else {
      r.setStart(ed, 0);
      r.collapse(true);
    }

    sel.removeAllRanges();
    sel.addRange(r);
  }

  // Прибирає сміттєві <span style="...">, некоректні <p><ul> та порожні <p></p>, які Chrome дописує після formatBlock/списків
  function cleanStraySpans(ed) {
    let changed = false;
    ed.querySelectorAll("[style]").forEach((el) => {
      el.removeAttribute("style");
      changed = true;
    });
    ed.querySelectorAll("span").forEach((sp) => {
      if (sp.attributes.length === 0) {
        while (sp.firstChild) sp.parentNode.insertBefore(sp.firstChild, sp);
        sp.remove();
        changed = true;
      }
    });
    // Прибираємо вкладені <h2>/<h3> всередині <li>, якщо такі з'явилися
    ed.querySelectorAll("li h2, li h3").forEach((h) => {
      while (h.firstChild) h.parentNode.insertBefore(h.firstChild, h);
      h.remove();
      changed = true;
    });
    // Виносимо <ul>/<ol>, якщо Chrome вклав список всередину <p> або <div>
    ed.querySelectorAll("p > ul, p > ol, div > ul, div > ol").forEach((list) => {
      const parent = list.parentNode;
      if (parent && parent !== ed && parent.parentNode) {
        parent.parentNode.insertBefore(list, parent.nextSibling);
        if (parent.textContent.trim() === "" && !parent.querySelector("br, img")) {
          parent.remove();
        }
        changed = true;
      }
    });
    // Прибираємо порожні <p></p> без тексту і без <br> (включно з порожніми Text("") вузлами Chrome)
    ed.querySelectorAll("p").forEach((p) => {
      if (p.textContent === "" && !p.querySelector("br, img") && ed.children.length > 1) {
        p.remove();
        changed = true;
      }
    });
    return changed;
  }

  // Загортає "голі" текстові вузли верхнього рівня в <p>
  function normalizeTopLevelInline(ed) {
    const blockTags = new Set(["P", "H1", "H2", "H3", "UL", "OL", "BLOCKQUOTE", "DIV"]);
    let child = ed.firstChild;
    while (child) {
      const isInline = child.nodeType === 3 || (child.nodeType === 1 && !blockTags.has(child.tagName));
      if (isInline) {
        const p = document.createElement("p");
        ed.insertBefore(p, child);
        while (child && (child.nodeType === 3 || (child.nodeType === 1 && !blockTags.has(child.tagName)))) {
          const next = child.nextSibling;
          p.appendChild(child);
          child = next;
        }
        if (p.childNodes.length === 0) p.innerHTML = "<br>";
      } else {
        child = child.nextSibling;
      }
    }
    if (ed.children.length === 0) {
      const p = document.createElement("p");
      p.innerHTML = "<br>";
      ed.appendChild(p);
    }
  }

  function topLevelChildOf(ed, node) {
    let cur = node;
    while (cur && cur.parentNode !== ed) {
      cur = cur.parentNode;
    }
    return cur && cur.nodeType === 1 ? cur : null;
  }

  function getTouchedTopBlocks(ed, range) {
    const startBlock = topLevelChildOf(ed, range.startContainer);
    if (range.collapsed) {
      return startBlock ? [startBlock] : ed.firstElementChild ? [ed.firstElementChild] : [];
    }

    const endBlock = topLevelChildOf(ed, range.endContainer);
    if (startBlock && endBlock) {
      const children = Array.from(ed.children);
      const i1 = children.indexOf(startBlock);
      const i2 = children.indexOf(endBlock);
      if (i1 !== -1 && i2 !== -1) {
        const from = Math.min(i1, i2);
        const to = Math.max(i1, i2);
        return children.slice(from, to + 1);
      }
    }

    if (startBlock) return [startBlock];
    return ed.firstElementChild ? [ed.firstElementChild] : [];
  }

  // Надійне перемикання блоку між <p> і <h2> зі збереженням точного виділення (без "стрибання")
  function setBlockFormat(ed, requestedTag) {
    ensureSelectionInEditor(ed);
    const saved = saveSelectionOffsets(ed);

    // Якщо курсор у списку — спочатку коректно виходимо зі списку
    const selNow = window.getSelection();
    if (selNow && selNow.rangeCount > 0) {
      if (findAncestorTag(ed, selNow.anchorNode, ["UL"])) {
        document.execCommand("insertUnorderedList", false, null);
      } else if (findAncestorTag(ed, selNow.anchorNode, ["OL"])) {
        document.execCommand("insertOrderedList", false, null);
      }
    }

    normalizeTopLevelInline(ed);
    restoreSelectionOffsets(ed, saved);

    const sel = window.getSelection();
    if (!sel || sel.rangeCount === 0) return;
    const range = sel.getRangeAt(0);
    const touched = getTouchedTopBlocks(ed, range);

    const targetUpper = requestedTag.toUpperCase();
    const allAlreadyTarget =
      touched.length > 0 && touched.every((el) => el.tagName === targetUpper);
    const finalTag = targetUpper === "H2" && allAlreadyTarget ? "P" : targetUpper;

    touched.forEach((el) => {
      if (el.tagName === "UL" || el.tagName === "OL") return;
      if (el.tagName !== finalTag) {
        const next = document.createElement(finalTag.toLowerCase());
        while (el.firstChild) next.appendChild(el.firstChild);
        if (next.childNodes.length === 0) next.innerHTML = "<br>";
        el.parentNode.replaceChild(next, el);
      }
    });

    cleanStraySpans(ed);
    restoreSelectionOffsets(ed, saved);
  }

  function toggleListFormat(ed, listCmd) {
    ensureSelectionInEditor(ed);
    const sel = window.getSelection();
    // Якщо зараз стоїмо на H2/H3 — спершу переводимо в <p>, щоб не було <li><h2>...</h2></li>
    if (sel && sel.rangeCount > 0 && findAncestorTag(ed, sel.anchorNode, ["H2", "H3"])) {
      setBlockFormat(ed, "P");
    }

    document.execCommand(listCmd, false, null);

    // Очищаємо можливі сміттєві <span> від Chrome без втрати курсора
    const savedAfter = saveSelectionOffsets(ed);
    if (cleanStraySpans(ed)) {
      restoreSelectionOffsets(ed, savedAfter);
    }
  }

  function clearAllFormatting(ed) {
    ensureSelectionInEditor(ed);
    // 1. Спочатку скидаємо блочне форматування (списки та H2 -> <p>)
    setBlockFormat(ed, "P");

    const saved = saveSelectionOffsets(ed);
    const sel = window.getSelection();
    if (sel && sel.rangeCount > 0) {
      const range = sel.getRangeAt(0);
      if (range.collapsed) {
        // Якщо нічого не виділено — прибираємо інлайн-теги з поточного абзацу
        const curBlock = findAncestorTag(ed, range.startContainer, ["P", "DIV"]);
        if (curBlock) {
          curBlock.querySelectorAll("b, strong, i, em, u, a, span").forEach((el) => {
            while (el.firstChild) el.parentNode.insertBefore(el.firstChild, el);
            el.remove();
          });
        }
      } else {
        document.execCommand("removeFormat", false, null);
        document.execCommand("unlink", false, null);
      }
    }
    cleanStraySpans(ed);
    restoreSelectionOffsets(ed, saved);
  }

  function updateToolbarState(card) {
    if (!card) return;
    const ed = card.querySelector(".block-rich-editor");
    const toolbar = card.querySelector(".rt-toolbar");
    if (!ed || !toolbar) return;

    const sel = window.getSelection();
    const inside = Boolean(sel && sel.rangeCount > 0 && ed.contains(sel.anchorNode));
    const anchor = inside ? sel.anchorNode : null;

    const inH2 = inside && Boolean(findAncestorTag(ed, anchor, ["H2", "H3"]));
    const inUL = inside && Boolean(findAncestorTag(ed, anchor, ["UL"]));
    const inOL = inside && Boolean(findAncestorTag(ed, anchor, ["OL"]));
    const inLink = inside && Boolean(findAncestorTag(ed, anchor, ["A"]));
    const isNormal = inside && !inH2 && !inUL && !inOL;

    // У Chrome queryCommandState('bold') дає true всередині H2 через CSS font-weight:700
    let isBold = false;
    let isItalic = false;
    let isUnderline = false;
    if (inside) {
      isBold = inH2
        ? Boolean(findAncestorTag(ed, anchor, ["B", "STRONG"]))
        : Boolean(document.queryCommandState("bold"));
      isItalic = Boolean(document.queryCommandState("italic"));
      isUnderline = Boolean(document.queryCommandState("underline"));
    }

    const setActive = (selector, active) => {
      const btn = toolbar.querySelector(selector);
      if (btn) btn.classList.toggle("rt-active", Boolean(active));
    };

    setActive("[data-rt-normal]", isNormal);
    setActive('[data-rt-heading="H2"]', inH2);
    setActive('[data-rt-cmd="bold"]', isBold);
    setActive('[data-rt-cmd="italic"]', isItalic);
    setActive('[data-rt-cmd="underline"]', isUnderline);
    setActive('[data-rt-list="insertUnorderedList"]', inUL);
    setActive('[data-rt-list="insertOrderedList"]', inOL);
    setActive("[data-rt-link]", inLink);
  }

  function attachEditor(card, ed, initialHtml) {
    if (!ed) return;
    ed.innerHTML = initialHtml || "";

    ed.addEventListener("paste", (e) => {
      e.preventDefault();
      const text = (e.clipboardData || window.clipboardData).getData("text/plain");
      document.execCommand("insertText", false, text);
      updateToolbarState(card);
    });

    ed.addEventListener("keydown", (e) => {
      if (e.key === "Enter" && !e.shiftKey) {
        const sel = window.getSelection();
        if (sel && sel.rangeCount > 0 && sel.isCollapsed) {
          const heading = findAncestorTag(ed, sel.anchorNode, ["H2", "H3"]);
          if (heading) {
            const afterRange = document.createRange();
            afterRange.selectNodeContents(heading);
            afterRange.setStart(sel.anchorNode, sel.anchorOffset);
            if (afterRange.toString().trim() === "") {
              e.preventDefault();
              const p = document.createElement("p");
              p.innerHTML = "<br>";
              heading.parentNode.insertBefore(p, heading.nextSibling);
              const r = document.createRange();
              r.setStart(p, 0);
              r.collapse(true);
              sel.removeAllRanges();
              sel.addRange(r);
              updateToolbarState(card);
            }
          }
        }
      }
    });

    ed.addEventListener("focus", () => {
      try {
        document.execCommand("defaultParagraphSeparator", false, "p");
      } catch (_) {}
      updateToolbarState(card);
    });
    ["keyup", "mouseup"].forEach((ev) => {
      ed.addEventListener(ev, () => updateToolbarState(card));
    });
  }

  function bindContainer(containerEl, options) {
    if (!containerEl) return;
    const isOpen = options && typeof options.isOpen === "function" ? options.isOpen : () => true;

    // Забороняємо кнопкам панелі забирати фокус із редактора при натисканні
    containerEl.addEventListener("mousedown", (e) => {
      if (e.target.closest(".rt-toolbar button")) {
        e.preventDefault();
      }
    });

    // Оновлюємо підсвітку активних кнопок при русі курсора/виділенні
    document.addEventListener("selectionchange", () => {
      if (!isOpen()) return;
      const sel = window.getSelection();
      if (!sel || sel.rangeCount === 0) return;
      const anchorEl = sel.anchorNode && sel.anchorNode.nodeType === 3 ? sel.anchorNode.parentElement : sel.anchorNode;
      const card = anchorEl && anchorEl.closest ? anchorEl.closest("[data-block-uid]") : null;
      if (card && containerEl.contains(card)) updateToolbarState(card);
    });
  }

  function handleToolbarClick(e, card, options) {
    if (!card) return false;
    const onError = options && typeof options.onError === "function" ? options.onError : () => {};

    // Звичайний текст (P)
    const rtNormal = e.target.closest("[data-rt-normal]");
    if (rtNormal) {
      const ed = card.querySelector(".block-rich-editor");
      if (ed) {
        setBlockFormat(ed, "P");
        updateToolbarState(card);
      }
      return true;
    }

    // Підзаголовок H2 (перемикач H2 <-> P без стрибання курсора)
    const rtHeading = e.target.closest("[data-rt-heading]");
    if (rtHeading) {
      const ed = card.querySelector(".block-rich-editor");
      if (ed) {
        setBlockFormat(ed, rtHeading.dataset.rtHeading);
        updateToolbarState(card);
      }
      return true;
    }

    // Жирний / Курсив / Підкреслений
    const rtCmd = e.target.closest("[data-rt-cmd]");
    if (rtCmd) {
      const ed = card.querySelector(".block-rich-editor");
      if (ed) {
        ensureSelectionInEditor(ed);
        document.execCommand(rtCmd.dataset.rtCmd, false, null);
        updateToolbarState(card);
      }
      return true;
    }

    // Списки (• / 1.)
    const rtList = e.target.closest("[data-rt-list]");
    if (rtList) {
      const ed = card.querySelector(".block-rich-editor");
      if (ed) {
        toggleListFormat(ed, rtList.dataset.rtList);
        updateToolbarState(card);
      }
      return true;
    }

    // Посилання (зі збереженням виділення до відкриття prompt)
    const rtLink = e.target.closest("[data-rt-link]");
    if (rtLink) {
      const ed = card.querySelector(".block-rich-editor");
      if (ed) {
        ensureSelectionInEditor(ed);
        const sel = window.getSelection();
        const savedRange = sel && sel.rangeCount > 0 ? sel.getRangeAt(0).cloneRange() : null;
        const existingA = sel && sel.rangeCount > 0 ? findAncestorTag(ed, sel.anchorNode, ["A"]) : null;
        const initialUrl = existingA ? existingA.getAttribute("href") || "https://" : "https://";

        const url = window.prompt(
          existingA ? "Змініть посилання (або залиште порожнім, щоб прибрати):" : "Вставте посилання (https://...):",
          initialUrl
        );

        ed.focus();
        if (savedRange && sel) {
          sel.removeAllRanges();
          sel.addRange(savedRange);
        }

        if (url === null) {
          updateToolbarState(card);
          return true;
        }
        const trimmed = url.trim();
        if (trimmed === "" && existingA) {
          document.execCommand("unlink", false, null);
        } else if (/^https?:\/\/|mailto:|tel:|\//i.test(trimmed)) {
          document.execCommand("createLink", false, trimmed);
        } else {
          onError("Посилання має починатися з https://, http:// або /");
        }
        updateToolbarState(card);
      }
      return true;
    }

    // Очистити ВСЕ форматування (і H2/списки, і B/I/U/посилання)
    const rtClear = e.target.closest("[data-rt-clear]");
    if (rtClear) {
      const ed = card.querySelector(".block-rich-editor");
      if (ed) {
        clearAllFormatting(ed);
        updateToolbarState(card);
      }
      return true;
    }

    return false;
  }

  window.VspRichEditor = {
    attachEditor,
    bindContainer,
    handleToolbarClick,
    updateToolbarState,
  };
})();
