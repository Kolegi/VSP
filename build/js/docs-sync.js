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
    // Додаємо ?v=... лише для локальних/сайтових файлів (не ламаємо зовнішні Google Drive лінки)
    var isExternal = /^https?:\/\//i.test(href) && href.indexOf(window.location.origin) !== 0;
    if (isExternal) return href;
    var hashIdx = href.indexOf("#");
    var hash = hashIdx >= 0 ? href.slice(hashIdx) : "";
    var base = hashIdx >= 0 ? href.slice(0, hashIdx) : href;
    // Замінюємо існуючий ?v= або додаємо новий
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

    // 1. Стандартні картки: контейнери з прямими дітьми <a class="...rounded-xl...bg-white-09...">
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

    // 2. Текстові посилання (якщо стандартних карток на сторінці немає)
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

    // Якір для збереження позиції посилань усередині змішаного текстового контейнера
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

    // Визначаємо фінальний порядок
    var finalNodes = [];
    var used = {};

    for (var o = 0; o < order.length; o++) {
      var ok = order[o];
      if (nodesByKey[ok] && !used[ok]) {
        finalNodes.push(nodesByKey[ok]);
        used[ok] = true;
      }
    }

    // Додані елементи, яких ще немає в order — зверху або після існуючих
    var remainingKeys = Object.keys(nodesByKey);
    for (var r = 0; r < remainingKeys.length; r++) {
      var rk = remainingKeys[r];
      if (!used[rk]) {
        finalNodes.push(nodesByKey[rk]);
        used[rk] = true;
      }
    }

    // Переставляємо DOM-елементи біля якоря
    var frag = document.createDocumentFragment();
    for (var f = 0; f < finalNodes.length; f++) {
      frag.appendChild(finalNodes[f]);
    }
    container.insertBefore(frag, anchor);
    if (anchor.parentNode) {
      anchor.parentNode.removeChild(anchor);
    }
  }

  function renderCustomSection(cs) {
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

  function applyCustomSections(customSections) {
    if (!Array.isArray(customSections) || customSections.length === 0) return;

    var topList = [];
    var bottomList = [];
    for (var i = 0; i < customSections.length; i++) {
      var cs = customSections[i];
      if (!cs || !Array.isArray(cs.items) || cs.items.length === 0) continue;
      if (cs.position === "bottom") {
        bottomList.push(cs);
      } else {
        topList.push(cs);
      }
    }

    var docBlocks = document.querySelectorAll(".documets");
    var footer = document.getElementById("footer-container");

    if (topList.length > 0) {
      var topFrag = document.createDocumentFragment();
      for (var t = 0; t < topList.length; t++) {
        topFrag.appendChild(renderCustomSection(topList[t]));
      }
      if (docBlocks.length > 0 && docBlocks[0].parentNode) {
        docBlocks[0].parentNode.insertBefore(topFrag, docBlocks[0]);
      } else if (footer && footer.parentNode) {
        footer.parentNode.insertBefore(topFrag, footer);
      } else {
        document.body.appendChild(topFrag);
      }
    }

    if (bottomList.length > 0) {
      var botFrag = document.createDocumentFragment();
      for (var b = 0; b < bottomList.length; b++) {
        botFrag.appendChild(renderCustomSection(bottomList[b]));
      }
      if (docBlocks.length > 0) {
        var lastDoc = docBlocks[docBlocks.length - 1];
        if (lastDoc.parentNode) {
          lastDoc.parentNode.insertBefore(botFrag, lastDoc.nextSibling);
        }
      } else if (footer && footer.parentNode) {
        footer.parentNode.insertBefore(botFrag, footer);
      } else {
        document.body.appendChild(botFrag);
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

        if (Array.isArray(data.custom_sections) && data.custom_sections.length > 0) {
          applyCustomSections(data.custom_sections);
        }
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
