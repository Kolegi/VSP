(function () {
  "use strict";

  function getCurrentPageName() {
    var path = window.location.pathname || "/";
    if (path === "/" || path === "") {
      return "index.html";
    }
    var parts = path.split("/");
    var last = parts[parts.length - 1] || "";
    if (!/^[a-zA-Z0-9_\-]+\.html$/.test(last)) {
      return null;
    }
    return last;
  }

  function withVersion(href, version) {
    if (!href) return "#";
    var ver = Number(version || 0);
    if (!ver) return href;
    var isExternal = /^https?:\/\//i.test(href) && href.indexOf(window.location.origin) !== 0;
    if (isExternal) return href;
    var hashIdx = href.indexOf("#");
    var hash = hashIdx >= 0 ? href.slice(hashIdx) : "";
    var base = hashIdx >= 0 ? href.slice(0, hashIdx) : href;
    if (/[?&]v=[^&]*/.test(base)) {
      base = base.replace(/([?&])v=[^&]*/, "$1v=" + ver);
    } else {
      base += (base.indexOf("?") >= 0 ? "&" : "?") + "v=" + ver;
    }
    return base + hash;
  }

  function createCardElement(item) {
    var a = document.createElement("a");
    a.target = "_blank";
    a.rel = "noopener noreferrer";
    a.className =
      "flex justify-between items-center px-5 py-4 bg-white-09 rounded-xl group hover:bg-[#F3F3F3]";
    a.href = withVersion(item.href, item.version);

    var left = document.createElement("div");
    left.className = "flex items-center gap-[10px]";

    var img = document.createElement("img");
    img.src = item.icon === "web" ? "./image/svg/web.svg" : "./image/svg/img-png.svg";
    img.alt = item.icon === "web" ? "web link" : "file png";

    var p = document.createElement("p");
    p.className = "text-s font-normal text-grey-02 text-start group-hover:text-main";
    p.textContent = item.title || "";

    left.appendChild(img);
    left.appendChild(p);

    var right = document.createElement("div");
    right.className = "flex justify-center items-center size-[14px] ml-[10px]";

    var svgNS = "http://www.w3.org/2000/svg";
    var xlinkNS = "http://www.w3.org/1999/xlink";
    var svg = document.createElementNS(svgNS, "svg");
    svg.setAttribute("class", "text-current text-grey-02 group-hover:text-main");
    svg.setAttribute("width", "24");
    svg.setAttribute("height", "24");

    var use = document.createElementNS(svgNS, "use");
    use.setAttributeNS(xlinkNS, "xlink:href", "./image/svg/sprite.svg#icon-arrow-top-right");
    use.setAttribute("href", "./image/svg/sprite.svg#icon-arrow-top-right");
    svg.appendChild(use);
    right.appendChild(svg);

    a.appendChild(left);
    a.appendChild(right);
    return a;
  }

  function createTextLinkElement(item, templateClass) {
    var a = document.createElement("a");
    a.target = "_blank";
    a.rel = "noopener noreferrer";
    a.className = templateClass || "text-p-lg hover:text-main underline text-[#07449F]";
    a.href = withVersion(item.href, item.version);
    a.textContent = item.title || "";
    return a;
  }

  function findPageSections() {
    var sections = [];
    var allElements = document.body.querySelectorAll("*");

    for (var i = 0; i < allElements.length; i++) {
      var el = allElements[i];
      var directCards = [];
      for (var c = 0; c < el.children.length; c++) {
        var ch = el.children[c];
        if (
          ch.tagName === "A" &&
          ch.classList.contains("rounded-xl") &&
          ch.classList.contains("bg-white-09")
        ) {
          directCards.push(ch);
        }
      }
      if (directCards.length > 0) {
        sections.push({
          id: "sec_" + sections.length,
          style: "cards",
          container: el,
          links: directCards,
        });
      }
    }

    if (sections.length === 0) {
      for (var j = 0; j < allElements.length; j++) {
        var el2 = allElements[j];
        var directLinks = [];
        for (var k = 0; k < el2.children.length; k++) {
          var ch2 = el2.children[k];
          if (
            ch2.tagName === "A" &&
            typeof ch2.className === "string" &&
            ch2.className.indexOf("text-[#07449F]") !== -1
          ) {
            directLinks.push(ch2);
          }
        }
        if (directLinks.length > 0) {
          sections.push({
            id: "sec_" + sections.length,
            style: "links",
            container: el2,
            links: directLinks,
          });
        }
      }
    }

    return sections;
  }

  function applySectionChanges(secObj, secData) {
    if (!secData) return;
    var overrides = secData.overrides || {};
    var added = Array.isArray(secData.added) ? secData.added : [];
    var order = Array.isArray(secData.order) ? secData.order : [];

    var container = secObj.container;
    var isCards = secObj.style === "cards";
    var templateLinkClass =
      !isCards && secObj.links.length > 0
        ? secObj.links[0].className
        : "text-p-lg hover:text-main underline text-[#07449F]";

    var anchor = document.createComment("vsp-docs-anchor");
    if (secObj.links.length > 0) {
      container.insertBefore(anchor, secObj.links[0]);
    } else {
      container.appendChild(anchor);
    }

    var nodesByKey = {};

    for (var i = 0; i < secObj.links.length; i++) {
      var key = "h:" + i;
      var node = secObj.links[i];
      var ov = overrides[key];

      if (ov && ov.hidden) {
        if (node.parentNode) node.parentNode.removeChild(node);
        continue;
      }

      if (ov) {
        if (typeof ov.title === "string") {
          if (isCards) {
            var p = node.querySelector("p");
            if (p) {
              p.textContent = ov.title;
            } else {
              node.textContent = ov.title;
            }
          } else {
            node.textContent = ov.title;
          }
        }
        if (typeof ov.href === "string" && ov.href !== "") {
          node.setAttribute("href", withVersion(ov.href, ov.version));
          node.setAttribute("target", "_blank");
          node.setAttribute("rel", "noopener noreferrer");
        }
        if (isCards && typeof ov.icon === "string") {
          var img = node.querySelector("img");
          if (img) {
            img.src = ov.icon === "web" ? "./image/svg/web.svg" : "./image/svg/img-png.svg";
          }
        }
      }

      nodesByKey[key] = node;
    }

    for (var a = 0; a < added.length; a++) {
      var addItem = added[a];
      if (!addItem || !addItem.id) continue;
      var dKey = "d:" + addItem.id;
      nodesByKey[dKey] = isCards
        ? createCardElement(addItem)
        : createTextLinkElement(addItem, templateLinkClass);
    }

    var finalNodes = [];
    var used = {};

    for (var o = 0; o < order.length; o++) {
      var ok = order[o];
      if (nodesByKey[ok] && !used[ok]) {
        finalNodes.push(nodesByKey[ok]);
        used[ok] = true;
      }
    }

    var remainingKeys = Object.keys(nodesByKey);
    for (var r = 0; r < remainingKeys.length; r++) {
      var rk = remainingKeys[r];
      if (!used[rk]) {
        finalNodes.push(nodesByKey[rk]);
        used[rk] = true;
      }
    }

    var frag = document.createDocumentFragment();
    for (var f = 0; f < finalNodes.length; f++) {
      frag.appendChild(finalNodes[f]);
    }
    container.insertBefore(frag, anchor);
    if (anchor.parentNode) {
      anchor.parentNode.removeChild(anchor);
    }
  }

  function renderOuterCustomSection(cs) {
    var outer = document.createElement("div");
    outer.className = "documets mt-14";
    outer.setAttribute("data-vsp-custom-section", cs.id || "");

    var wrapper = document.createElement("div");
    wrapper.className = "wrapper";

    var col = document.createElement("div");
    col.className = "flex flex-col gap-5";

    var heading = document.createElement("h2");
    heading.className = "text-5xl text-grey-02";
    heading.textContent = cs.title || "Документація";

    var list = document.createElement("div");
    list.className = "flex flex-col gap-1";

    var items = Array.isArray(cs.items) ? cs.items : [];
    for (var i = 0; i < items.length; i++) {
      list.appendChild(createCardElement(items[i]));
    }

    col.appendChild(heading);
    col.appendChild(list);
    wrapper.appendChild(col);
    outer.appendChild(wrapper);
    return outer;
  }

  function detectInnerHeadingTemplate(parentEl) {
    var subH = parentEl.querySelector("h5, h4, h3, h2");
    if (subH) {
      return { tag: subH.tagName.toLowerCase(), className: subH.className || "text-xs font-normal text-grey-04" };
    }
    return { tag: "h5", className: "text-xs font-normal text-grey-04" };
  }

  function renderInnerCustomSection(cs, headingTpl) {
    var wrap = document.createElement("div");
    wrap.className = "flex flex-col gap-3";
    wrap.setAttribute("data-vsp-custom-section", cs.id || "");

    var tag = headingTpl && headingTpl.tag ? headingTpl.tag : "h5";
    var heading = document.createElement(tag);
    heading.className = headingTpl && headingTpl.className ? headingTpl.className : "text-xs font-normal text-grey-04";
    heading.textContent = cs.title || "Документація";

    var list = document.createElement("div");
    list.className = "flex flex-col gap-1";

    var items = Array.isArray(cs.items) ? cs.items : [];
    for (var i = 0; i < items.length; i++) {
      list.appendChild(createCardElement(items[i]));
    }

    wrap.appendChild(heading);
    wrap.appendChild(list);
    return wrap;
  }

  function countSectionsInside(el, domSections) {
    var count = 0;
    for (var i = 0; i < domSections.length; i++) {
      if (el.contains(domSections[i].container)) count++;
    }
    return count;
  }

  function isStandaloneHeading(el) {
    if (!el || el.nodeType !== 1) return false;
    var tag = el.tagName.toUpperCase();
    if (/^H[1-6]$/.test(tag)) return true;
    if (tag === "P" && !el.querySelector("a")) return true;
    return false;
  }

  /**
   * Знаходить переміщуваний DOM-блок для кожної HTML-секції (разом із її заголовком).
   */
  function resolveSectionUnits(domSections) {
    var units = {};
    var claimedHeadings = [];

    for (var i = 0; i < domSections.length; i++) {
      var sec = domSections[i];
      var el = sec.container;

      // Піднімаємось вгору, поки батьківський контейнер містить ЛИШЕ цю одну секцію
      // і не є службовою обгорткою всієї сторінки
      while (el.parentNode && el.parentNode !== document.body) {
        var p = el.parentNode;
        if (
          p.id === "header-container" ||
          p.id === "footer-container" ||
          p.classList.contains("title-page") ||
          p.querySelector(".title-page, #header-container, #footer-container")
        ) {
          break;
        }
        if (countSectionsInside(p, domSections) > 1) {
          break;
        }
        // Зупиняємось на .documets, якщо це єдина секція в .documets
        if (el.classList.contains("documets")) {
          break;
        }
        el = p;
      }

      var nodes = [el];
      var prev = el.previousElementSibling;
      if (
        prev &&
        isStandaloneHeading(prev) &&
        claimedHeadings.indexOf(prev) === -1 &&
        countSectionsInside(prev, domSections) === 0
      ) {
        nodes = [prev, el];
        claimedHeadings.push(prev);
      }

      units[sec.id] = {
        id: sec.id,
        parent: el.parentNode,
        nodes: nodes,
      };
    }

    return units;
  }

  function applySectionsAndCustomOrder(domSections, customSections, sectionOrder) {
    var customList = Array.isArray(customSections) ? customSections : [];
    var orderList = Array.isArray(sectionOrder) ? sectionOrder : [];

    var nonEmptyCustomById = {};
    var topCustom = [];
    var bottomCustom = [];
    for (var c = 0; c < customList.length; c++) {
      var cs = customList[c];
      if (!cs || !cs.id || !Array.isArray(cs.items) || cs.items.length === 0) continue;
      nonEmptyCustomById[cs.id] = cs;
      if (cs.position === "bottom") {
        bottomCustom.push(cs);
      } else {
        topCustom.push(cs);
      }
    }

    // Якщо на сторінці немає жодної HTML-секції — рендеримо власні секції у заданому порядку перед футером
    if (domSections.length === 0) {
      var defaultIds = [];
      for (var t = 0; t < topCustom.length; t++) defaultIds.push(topCustom[t].id);
      for (var b = 0; b < bottomCustom.length; b++) defaultIds.push(bottomCustom[b].id);

      var orderedEmptyIds = [];
      var usedEmpty = {};
      for (var oi = 0; oi < orderList.length; oi++) {
        if (nonEmptyCustomById[orderList[oi]] && !usedEmpty[orderList[oi]]) {
          orderedEmptyIds.push(orderList[oi]);
          usedEmpty[orderList[oi]] = true;
        }
      }
      for (var di = 0; di < defaultIds.length; di++) {
        if (!usedEmpty[defaultIds[di]]) {
          orderedEmptyIds.push(defaultIds[di]);
          usedEmpty[defaultIds[di]] = true;
        }
      }
      if (orderedEmptyIds.length === 0) return;

      var footer = document.getElementById("footer-container");
      var fragEmpty = document.createDocumentFragment();
      for (var fi = 0; fi < orderedEmptyIds.length; fi++) {
        fragEmpty.appendChild(renderOuterCustomSection(nonEmptyCustomById[orderedEmptyIds[fi]]));
      }
      if (footer && footer.parentNode) {
        footer.parentNode.insertBefore(fragEmpty, footer);
      } else {
        document.body.appendChild(fragEmpty);
      }
      return;
    }

    // Якщо немає ані custom_sections, ані section_order — нічого переставляти не потрібно
    if (Object.keys(nonEmptyCustomById).length === 0 && orderList.length === 0) {
      return;
    }

    // Будуємо фінальний порядок усіх секцій (HTML + непусті custom)
    var defaultAll = [];
    for (var t2 = 0; t2 < topCustom.length; t2++) defaultAll.push(topCustom[t2].id);
    for (var s = 0; s < domSections.length; s++) defaultAll.push(domSections[s].id);
    for (var b2 = 0; b2 < bottomCustom.length; b2++) defaultAll.push(bottomCustom[b2].id);

    var validIds = {};
    for (var v = 0; v < defaultAll.length; v++) validIds[defaultAll[v]] = true;

    var finalOrder = [];
    var used = {};
    for (var k = 0; k < orderList.length; k++) {
      var sid = orderList[k];
      if (validIds[sid] && !used[sid]) {
        finalOrder.push(sid);
        used[sid] = true;
      }
    }
    for (var d = 0; d < defaultAll.length; d++) {
      if (!used[defaultAll[d]]) {
        finalOrder.push(defaultAll[d]);
        used[defaultAll[d]] = true;
      }
    }

    var units = resolveSectionUnits(domSections);
    var firstHtmlUnit = units[domSections[0].id];
    var commonParent = firstHtmlUnit ? firstHtmlUnit.parent : null;
    var allShareParent = !!commonParent;

    for (var u = 1; u < domSections.length; u++) {
      var un = units[domSections[u].id];
      if (!un || un.parent !== commonParent) {
        allShareParent = false;
        break;
      }
    }

    if (allShareParent && commonParent) {
      var isBodyLevel = commonParent === document.body;
      var headingTpl = isBodyLevel ? null : detectInnerHeadingTemplate(commonParent);

      var anchor = document.createComment("vsp-sections-anchor");
      commonParent.insertBefore(anchor, firstHtmlUnit.nodes[0]);

      var frag = document.createDocumentFragment();
      for (var p = 0; p < finalOrder.length; p++) {
        var id = finalOrder[p];
        if (units[id]) {
          var nList = units[id].nodes;
          for (var ni = 0; ni < nList.length; ni++) {
            frag.appendChild(nList[ni]);
          }
        } else if (nonEmptyCustomById[id]) {
          frag.appendChild(
            isBodyLevel
              ? renderOuterCustomSection(nonEmptyCustomById[id])
              : renderInnerCustomSection(nonEmptyCustomById[id], headingTpl)
          );
        }
      }

      commonParent.insertBefore(frag, anchor);
      if (anchor.parentNode) anchor.parentNode.removeChild(anchor);
      return;
    }

    // Запасний варіант для сторінок зі змішаними контейнерами: вставляємо кожну custom-секцію
    // відносно найближчої наступної або попередньої HTML-секції за finalOrder
    for (var m = 0; m < finalOrder.length; m++) {
      var cid = finalOrder[m];
      if (!nonEmptyCustomById[cid]) continue;

      var inserted = false;
      // Шукаємо найближчу наступну HTML-секцію
      for (var nextIdx = m + 1; nextIdx < finalOrder.length; nextIdx++) {
        var nextUnit = units[finalOrder[nextIdx]];
        if (nextUnit && nextUnit.parent) {
          var isNextBody = nextUnit.parent === document.body;
          var elNext = isNextBody
            ? renderOuterCustomSection(nonEmptyCustomById[cid])
            : renderInnerCustomSection(nonEmptyCustomById[cid], detectInnerHeadingTemplate(nextUnit.parent));
          nextUnit.parent.insertBefore(elNext, nextUnit.nodes[0]);
          inserted = true;
          break;
        }
      }
      if (!inserted) {
        // Інакше ставимо після останньої попередньої HTML-секції
        for (var prevIdx = m - 1; prevIdx >= 0; prevIdx--) {
          var prevUnit = units[finalOrder[prevIdx]];
          if (prevUnit && prevUnit.parent) {
            var isPrevBody = prevUnit.parent === document.body;
            var elPrev = isPrevBody
              ? renderOuterCustomSection(nonEmptyCustomById[cid])
              : renderInnerCustomSection(nonEmptyCustomById[cid], detectInnerHeadingTemplate(prevUnit.parent));
            var lastNode = prevUnit.nodes[prevUnit.nodes.length - 1];
            prevUnit.parent.insertBefore(elPrev, lastNode.nextSibling);
            inserted = true;
            break;
          }
        }
      }
      if (!inserted) {
        var ftr = document.getElementById("footer-container");
        var elEnd = renderOuterCustomSection(nonEmptyCustomById[cid]);
        if (ftr && ftr.parentNode) ftr.parentNode.insertBefore(elEnd, ftr);
        else document.body.appendChild(elEnd);
      }
    }
  }

  function syncDocuments() {
    var page = getCurrentPageName();
    if (!page) return;

    fetch("/api/documents.php?page=" + encodeURIComponent(page), {
      cache: "no-store",
      credentials: "same-origin",
    })
      .then(function (res) {
        if (!res.ok) return null;
        return res.json();
      })
      .then(function (data) {
        if (!data || !data.ok || !data.modified) return;

        var domSections = findPageSections();
        var secMap = data.sections || {};
        for (var i = 0; i < domSections.length; i++) {
          var sec = domSections[i];
          if (secMap[sec.id]) {
            applySectionChanges(sec, secMap[sec.id]);
          }
        }

        applySectionsAndCustomOrder(
          domSections,
          data.custom_sections || [],
          data.section_order || []
        );
      })
      .catch(function (err) {
        if (window.console && console.warn) {
          console.warn("VSP docs sync:", err);
        }
      });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", syncDocuments);
  } else {
    syncDocuments();
  }
})();
