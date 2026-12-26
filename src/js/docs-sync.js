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

  function findDocumetsAncestor(el) {
    var cur = el ? el.parentNode : null;
    while (cur && cur.nodeType === 1) {
      if (cur.classList && cur.classList.contains("documets")) return cur;
      cur = cur.parentNode;
    }
    return null;
  }

  function findPageSections() {
    var sections = [];
    var htmlGroups = [];
    var groupByEl = [];
    var allElements = document.body.querySelectorAll("*");

    function registerGroup(docEl) {
      for (var i = 0; i < groupByEl.length; i++) {
        if (groupByEl[i].el === docEl) return groupByEl[i].group;
      }
      var grp = {
        id: "grp_" + htmlGroups.length,
        el: docEl,
        sections: [],
      };
      groupByEl.push({ el: docEl, group: grp });
      htmlGroups.push(grp);
      return grp;
    }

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
        var docAnc = findDocumetsAncestor(el);
        var grp = registerGroup(docAnc);
        var sec = {
          id: "sec_" + sections.length,
          groupId: grp.id,
          style: "cards",
          container: el,
          links: directCards,
        };
        sections.push(sec);
        grp.sections.push(sec);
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
          var grp2 = registerGroup(null);
          var sec2 = {
            id: "sec_" + sections.length,
            groupId: grp2.id,
            style: "links",
            container: el2,
            links: directLinks,
          };
          sections.push(sec2);
          grp2.sections.push(sec2);
        }
      }
    }

    return { sections: sections, groups: htmlGroups };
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
            if (p) p.textContent = ov.title;
            else node.textContent = ov.title;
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
    if (anchor.parentNode) anchor.parentNode.removeChild(anchor);
  }

  function renderSubSectionBlock(cs) {
    var wrap = document.createElement("div");
    wrap.className = "flex flex-col gap-3";
    wrap.setAttribute("data-vsp-custom-section", cs.id || "");

    var h = document.createElement("h5");
    h.className = "text-xs font-normal text-grey-04";
    h.textContent = cs.title || "Підрозділ";

    var list = document.createElement("div");
    list.className = "flex flex-col gap-1";
    var items = Array.isArray(cs.items) ? cs.items : [];
    for (var i = 0; i < items.length; i++) {
      list.appendChild(createCardElement(items[i]));
    }

    wrap.appendChild(h);
    wrap.appendChild(list);
    return wrap;
  }

  function renderMainGroupBlock(cs, childSubSections, sectionOrder) {
    var hasDirect = Array.isArray(cs.items) && cs.items.length > 0;
    var nonEmptySubs = [];
    for (var s = 0; s < childSubSections.length; s++) {
      if (Array.isArray(childSubSections[s].items) && childSubSections[s].items.length > 0) {
        nonEmptySubs.push(childSubSections[s]);
      }
    }
    if (!hasDirect && nonEmptySubs.length === 0) return null;

    var outer = document.createElement("div");
    outer.className = "documets mt-14";
    outer.setAttribute("data-vsp-custom-group", cs.id || "");

    var wrapper = document.createElement("div");
    wrapper.className = "wrapper";

    var col = document.createElement("div");
    col.className = "flex flex-col gap-5";

    var h = document.createElement("h2");
    h.className = "text-5xl text-grey-02";
    h.textContent = cs.title || "Документація";
    col.appendChild(h);

    // Внутрішній порядок (прямі документи + підрозділи цього розділу)
    var childrenById = {};
    var defaultChildOrder = [];
    if (hasDirect) {
      var list = document.createElement("div");
      list.className = "flex flex-col gap-1";
      for (var i = 0; i < cs.items.length; i++) {
        list.appendChild(createCardElement(cs.items[i]));
      }
      childrenById[cs.id] = list;
      defaultChildOrder.push(cs.id);
    }
    for (var k = 0; k < nonEmptySubs.length; k++) {
      childrenById[nonEmptySubs[k].id] = renderSubSectionBlock(nonEmptySubs[k]);
      defaultChildOrder.push(nonEmptySubs[k].id);
    }

    var used = {};
    for (var o = 0; o < sectionOrder.length; o++) {
      var sid = sectionOrder[o];
      if (childrenById[sid] && !used[sid]) {
        col.appendChild(childrenById[sid]);
        used[sid] = true;
      }
    }
    for (var d = 0; d < defaultChildOrder.length; d++) {
      var did = defaultChildOrder[d];
      if (!used[did]) {
        col.appendChild(childrenById[did]);
        used[did] = true;
      }
    }

    wrapper.appendChild(col);
    outer.appendChild(wrapper);
    return outer;
  }

  function isSubHeading(el) {
    if (!el || el.nodeType !== 1) return false;
    var tag = el.tagName.toUpperCase();
    return tag === "H5" || tag === "H6" || tag === "H4" || tag === "H3" || (tag === "P" && !el.querySelector("a"));
  }

  function countGroupSectionsInside(el, grpSections) {
    var cnt = 0;
    for (var i = 0; i < grpSections.length; i++) {
      if (el.contains(grpSections[i].container)) cnt++;
    }
    return cnt;
  }

  /**
   * Застосовує порядок підрозділів, перейменування/приховування HTML-підрозділів
   * та вставляє власні підрозділи ВСЕРЕДИНІ конкретного HTML-розділу (.documets).
   */
  function applyInnerGroupLayout(grp, customSubs, sectionOrder, secMap) {
    var nonEmptySubs = [];
    for (var i = 0; i < customSubs.length; i++) {
      if (Array.isArray(customSubs[i].items) && customSubs[i].items.length > 0) {
        nonEmptySubs.push(customSubs[i]);
      }
    }

    var hasOrderForGroup = false;
    var hasSecTitleOrHide = false;
    for (var si0 = 0; si0 < grp.sections.length; si0++) {
      var sd = secMap[grp.sections[si0].id];
      if (sd && (sd.title || sd.hidden)) {
        hasSecTitleOrHide = true;
      }
    }
    for (var oi = 0; oi < sectionOrder.length; oi++) {
      for (var si = 0; si < grp.sections.length; si++) {
        if (sectionOrder[oi] === grp.sections[si].id) {
          hasOrderForGroup = true;
          break;
        }
      }
      if (hasOrderForGroup) break;
    }

    if (nonEmptySubs.length === 0 && !hasOrderForGroup && !hasSecTitleOrHide) return;
    if (grp.sections.length === 0) return;

    // Визначаємо локальний контейнер усередині .documets, де лежать усі секції цієї групи
    var units = {};
    var claimed = [];
    var stopAt = grp.el || document.body;

    for (var s = 0; s < grp.sections.length; s++) {
      var sec = grp.sections[s];
      var el = sec.container;
      while (el.parentNode && el.parentNode !== stopAt && el.parentNode !== document.body) {
        var p = el.parentNode;
        if (countGroupSectionsInside(p, grp.sections) > 1) break;
        if (p.querySelector("h1, h2")) break;
        if (p.classList && (p.classList.contains("wrapper") || p.classList.contains("documets"))) break;
        el = p;
      }
      var nodes = [el];
      var prev = el.previousElementSibling;
      if (prev && isSubHeading(prev) && claimed.indexOf(prev) === -1 && countGroupSectionsInside(prev, grp.sections) === 0) {
        nodes = [prev, el];
        claimed.push(prev);
      }

      // Застосовуємо перейменування або приховування HTML-підрозділу
      var secData = secMap[sec.id] || null;
      if (secData && secData.hidden) {
        for (var rm = 0; rm < nodes.length; rm++) {
          if (nodes[rm].parentNode) nodes[rm].parentNode.removeChild(nodes[rm]);
        }
        continue;
      }
      if (secData && secData.title) {
        var headingNode = null;
        if (nodes.length > 1 && isSubHeading(nodes[0])) {
          headingNode = nodes[0];
        } else if (nodes[0] && nodes[0].querySelector) {
          headingNode = nodes[0].querySelector("h5, h6, h4, h3");
        }
        if (headingNode) {
          headingNode.textContent = secData.title;
        }
      }

      units[sec.id] = { parent: el.parentNode, nodes: nodes };
    }

    // Якщо залишилися лише приховані секції і немає власних підрозділів — виходимо
    var firstVisibleUnit = null;
    for (var fv = 0; fv < grp.sections.length; fv++) {
      if (units[grp.sections[fv].id]) {
        firstVisibleUnit = units[grp.sections[fv].id];
        break;
      }
    }
    var innerParent = firstVisibleUnit ? firstVisibleUnit.parent : (grp.el ? (grp.el.querySelector(".flex.flex-col.gap-5") || grp.el.querySelector(".wrapper") || grp.el) : null);
    if (!innerParent) return;

    // Будуємо фінальний порядок для цієї групи
    var subById = {};
    var defaultIds = [];
    for (var g = 0; g < grp.sections.length; g++) {
      if (units[grp.sections[g].id]) defaultIds.push(grp.sections[g].id);
    }
    for (var c = 0; c < nonEmptySubs.length; c++) {
      subById[nonEmptySubs[c].id] = nonEmptySubs[c];
      defaultIds.push(nonEmptySubs[c].id);
    }

    var finalIds = [];
    var used = {};
    for (var o = 0; o < sectionOrder.length; o++) {
      var sid = sectionOrder[o];
      if ((units[sid] || subById[sid]) && !used[sid]) {
        finalIds.push(sid);
        used[sid] = true;
      }
    }
    for (var d = 0; d < defaultIds.length; d++) {
      if (!used[defaultIds[d]]) {
        finalIds.push(defaultIds[d]);
        used[defaultIds[d]] = true;
      }
    }

    var anchor = document.createComment("vsp-inner-group-anchor");
    if (firstVisibleUnit && firstVisibleUnit.nodes[0].parentNode === innerParent) {
      innerParent.insertBefore(anchor, firstVisibleUnit.nodes[0]);
    } else {
      innerParent.appendChild(anchor);
    }

    var frag = document.createDocumentFragment();
    for (var f = 0; f < finalIds.length; f++) {
      var fid = finalIds[f];
      if (units[fid] && units[fid].parent === innerParent) {
        for (var n = 0; n < units[fid].nodes.length; n++) {
          frag.appendChild(units[fid].nodes[n]);
        }
      } else if (subById[fid]) {
        frag.appendChild(renderSubSectionBlock(subById[fid]));
      }
    }
    innerParent.insertBefore(frag, anchor);
    if (anchor.parentNode) anchor.parentNode.removeChild(anchor);
  }

  function applyHierarchy(found, data) {
    var customList = Array.isArray(data.custom_sections) ? data.custom_sections : [];
    var sectionOrder = Array.isArray(data.section_order) ? data.section_order : [];
    var groupOrder = Array.isArray(data.group_order) ? data.group_order : [];
    var groupOverrides = data.group_overrides || {};
    var secMap = data.sections || {};

    var customMainTop = [];
    var customMainBottom = [];
    var customMainById = {};
    var customSubsByParent = {};

    var firstHtmlGroupId = found.groups.length > 0 ? found.groups[0].id : "";

    for (var i = 0; i < customList.length; i++) {
      var cs = customList[i];
      if (!cs || !cs.id) continue;
      if (cs.heading_style === "sub") {
        var pid = cs.parent_group_id || firstHtmlGroupId;
        if (!customSubsByParent[pid]) customSubsByParent[pid] = [];
        customSubsByParent[pid].push(cs);
      } else {
        customMainById[cs.id] = cs;
        if (cs.position === "bottom") customMainBottom.push(cs);
        else customMainTop.push(cs);
      }
    }

    // 1. Застосовуємо group_overrides (перейменування/приховування великих HTML-розділів) і внутрішній порядок
    var visibleHtmlGroups = [];
    for (var g = 0; g < found.groups.length; g++) {
      var hGrp = found.groups[g];
      var gov = groupOverrides[hGrp.id] || null;
      if (gov && gov.hidden) {
        if (hGrp.el && hGrp.el.parentNode) {
          hGrp.el.parentNode.removeChild(hGrp.el);
        }
        continue;
      }
      if (gov && gov.title && hGrp.el) {
        var gh = hGrp.el.querySelector("h1, h2");
        if (gh) gh.textContent = gov.title;
      }
      visibleHtmlGroups.push(hGrp);
      applyInnerGroupLayout(hGrp, customSubsByParent[hGrp.id] || [], sectionOrder, secMap);
    }

    // 2. Будуємо DOM-блоки для власних великих розділів (разом з їхніми підрозділами!)
    var groupDomById = {};
    var defaultGroupOrder = [];

    for (var t = 0; t < customMainTop.length; t++) {
      var topEl = renderMainGroupBlock(customMainTop[t], customSubsByParent[customMainTop[t].id] || [], sectionOrder);
      if (topEl) {
        groupDomById[customMainTop[t].id] = topEl;
        defaultGroupOrder.push(customMainTop[t].id);
      }
    }
    for (var hg = 0; hg < visibleHtmlGroups.length; hg++) {
      if (visibleHtmlGroups[hg].el) {
        groupDomById[visibleHtmlGroups[hg].id] = visibleHtmlGroups[hg].el;
        defaultGroupOrder.push(visibleHtmlGroups[hg].id);
      }
    }
    for (var b = 0; b < customMainBottom.length; b++) {
      var botEl = renderMainGroupBlock(customMainBottom[b], customSubsByParent[customMainBottom[b].id] || [], sectionOrder);
      if (botEl) {
        groupDomById[customMainBottom[b].id] = botEl;
        defaultGroupOrder.push(customMainBottom[b].id);
      }
    }

    var hasCustomMain = customMainTop.length > 0 || customMainBottom.length > 0;
    if (!hasCustomMain && groupOrder.length === 0) return;

    var finalGroupIds = [];
    var usedG = {};
    for (var go = 0; go < groupOrder.length; go++) {
      if (groupDomById[groupOrder[go]] && !usedG[groupOrder[go]]) {
        finalGroupIds.push(groupOrder[go]);
        usedG[groupOrder[go]] = true;
      }
    }
    for (var dg = 0; dg < defaultGroupOrder.length; dg++) {
      if (!usedG[defaultGroupOrder[dg]]) {
        finalGroupIds.push(defaultGroupOrder[dg]);
        usedG[defaultGroupOrder[dg]] = true;
      }
    }

    if (finalGroupIds.length === 0) return;

    var htmlDocEls = [];
    for (var h = 0; h < visibleHtmlGroups.length; h++) {
      if (visibleHtmlGroups[h].el && visibleHtmlGroups[h].el.parentNode) {
        htmlDocEls.push(visibleHtmlGroups[h].el);
      }
    }

    var targetParent = null;
    var insertRef = null;
    if (htmlDocEls.length > 0) {
      var p0 = htmlDocEls[0].parentNode;
      var sameParent = true;
      for (var k = 1; k < htmlDocEls.length; k++) {
        if (htmlDocEls[k].parentNode !== p0) {
          sameParent = false;
          break;
        }
      }
      if (sameParent) {
        targetParent = p0;
        insertRef = htmlDocEls[0];
      }
    }

    if (!targetParent) {
      var footer = document.getElementById("footer-container");
      targetParent = footer && footer.parentNode ? footer.parentNode : document.body;
      insertRef = footer || null;
    }

    var gAnchor = document.createComment("vsp-groups-anchor");
    if (insertRef && insertRef.parentNode === targetParent) {
      targetParent.insertBefore(gAnchor, insertRef);
    } else {
      targetParent.appendChild(gAnchor);
    }

    var gFrag = document.createDocumentFragment();
    for (var fg = 0; fg < finalGroupIds.length; fg++) {
      var elNode = groupDomById[finalGroupIds[fg]];
      if (elNode) gFrag.appendChild(elNode);
    }
    targetParent.insertBefore(gFrag, gAnchor);
    if (gAnchor.parentNode) gAnchor.parentNode.removeChild(gAnchor);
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

        // Оновлення головного заголовка сторінки (<h1>)
        if (typeof data.page_title === "string" && data.page_title.trim() !== "") {
          var mainH1 = document.querySelector(".title-page h1") || document.querySelector("h1");
          if (mainH1) mainH1.textContent = data.page_title.trim();
        }

        var found = findPageSections();
        var secMap = data.sections || {};
        for (var i = 0; i < found.sections.length; i++) {
          var sec = found.sections[i];
          if (secMap[sec.id]) {
            applySectionChanges(sec, secMap[sec.id]);
          }
        }

        applyHierarchy(found, data);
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
