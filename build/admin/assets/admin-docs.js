(function () {
  "use strict";

  const $ = (id) => document.getElementById(id);

  const docsState = {
    loaded: false,
    pages: [],
    recentPages: [],
    limits: { max_doc_mb: 50, allowed_ext: [] },
    search: "",
    selectedPage: null,
    pageData: null,
    archiveOpen: false,
    itemSearch: "",
    collapsedGroups: {},
    collapsedSubs: {},
    allCollapsed: false,
    // Стан модалок
    uploadSectionId: "",
    uploadQueue: [], // [{ file, title }]
    linkSectionId: "",
    editTarget: null, // { sectionId, item }
    replaceTarget: null, // { sectionId, item }
    moveTarget: null, // { fromSectionId, item }
    sectionModalMode: "create", // 'create' | 'edit' | 'rename_page' | 'rename_html_group' | 'rename_html_section'
    sectionEditId: "",
    sectionHeadingStyle: "main", // 'main' | 'sub'
    sectionParentGroupId: "",
  };

  function getCsrf() {
    if (window.VSP_ADMIN_BRIDGE && typeof window.VSP_ADMIN_BRIDGE.getCsrf === "function") {
      return window.VSP_ADMIN_BRIDGE.getCsrf();
    }
    return window.VSP_BOOT ? window.VSP_BOOT.csrf : "";
  }

  function toast(msg, type) {
    if (window.VSP_ADMIN_BRIDGE && typeof window.VSP_ADMIN_BRIDGE.showToast === "function") {
      window.VSP_ADMIN_BRIDGE.showToast(msg, type || "success");
    }
  }

  function escapeHtml(str) {
    return String(str || "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  function formatBytes(bytes) {
    if (!bytes || bytes < 1024) return bytes ? bytes + " Б" : "";
    if (bytes < 1024 * 1024) return Math.round(bytes / 1024) + " КБ";
    return (bytes / (1024 * 1024)).toFixed(1) + " МБ";
  }

  function suggestTitleFromFile(filename) {
    let base = String(filename || "").replace(/\.[^.]+$/, "");
    base = base.replace(/(?:_\d+|\s*\(\d+\))$/, "");
    base = base.replace(/_/g, " ").replace(/\s+/g, " ").trim();
    return base || "Документ";
  }

  function formatShortDate(iso) {
    if (!iso) return "";
    const d = new Date(iso);
    if (isNaN(d.getTime())) return iso;
    const dd = String(d.getDate()).padStart(2, "0");
    const mm = String(d.getMonth() + 1).padStart(2, "0");
    const yyyy = d.getFullYear();
    const hh = String(d.getHours()).padStart(2, "0");
    const mi = String(d.getMinutes()).padStart(2, "0");
    return `${dd}.${mm}.${yyyy} ${hh}:${mi}`;
  }

  async function docsApi(action, opts) {
    const options = opts || {};
    const method = options.method || "GET";
    const headers = { "X-CSRF-TOKEN": getCsrf() };
    let url = `./docs-api.php?action=${encodeURIComponent(action)}`;
    if (options.query) {
      url += "&" + options.query;
    }

    const fetchOpts = {
      method,
      credentials: "same-origin",
      headers,
    };

    if (options.formData) {
      options.formData.append("csrf", getCsrf());
      fetchOpts.body = options.formData;
    } else if (options.json) {
      headers["Content-Type"] = "application/json";
      fetchOpts.body = JSON.stringify(Object.assign({}, options.json, { csrf: getCsrf() }));
    }

    try {
      const res = await fetch(url, fetchOpts);
      const data = await res.json().catch(() => ({ ok: false, error: "Помилка відповіді сервера." }));
      return { ok: res.ok && !!data.ok, status: res.status, data };
    } catch (err) {
      return { ok: false, status: 0, data: { error: "Помилка мережі. Перевірте з'єднання." } };
    }
  }

  function openModal(id) {
    const m = $(id);
    if (m) m.classList.remove("hidden");
  }

  function closeModal(id) {
    const m = $(id);
    if (m) m.classList.add("hidden");
  }

  function showBoxError(id, msg) {
    const el = $(id);
    if (!el) return;
    if (!msg) {
      el.textContent = "";
      el.classList.add("hidden");
    } else {
      el.textContent = msg;
      el.classList.remove("hidden");
    }
  }

  // ==================== ЗАВАНТАЖЕННЯ СПИСКУ СТОРІНОК ====================

  async function loadPagesList(keepSelection) {
    const res = await docsApi("pages");
    if (!res.ok) {
      toast(res.data.error || "Не вдалося завантажити список сторінок.", "error");
      return;
    }

    docsState.loaded = true;
    docsState.pages = Array.isArray(res.data.pages) ? res.data.pages : [];
    docsState.recentPages = Array.isArray(res.data.recent_pages) ? res.data.recent_pages : [];
    if (res.data.limits) {
      docsState.limits = res.data.limits;
    }

    const editedCount = docsState.pages.filter((p) => p.has_edits).length;
    const tabBadge = $("tab-docs-count");
    if (tabBadge) {
      tabBadge.textContent = editedCount;
      tabBadge.classList.toggle("hidden", editedCount === 0);
    }

    const totalEl = $("docs-total-pages");
    if (totalEl) totalEl.textContent = `${docsState.pages.length} стор.`;

    const hint = $("docs-upload-hint");
    if (hint) {
      hint.textContent = `PDF, Word, Excel, PowerPoint, ZIP, JPG, PNG · до ${docsState.limits.max_doc_mb || 50} МБ за файл`;
    }

    renderPagesSidebar();

    if (!keepSelection && !docsState.selectedPage && docsState.recentPages.length > 0) {
      selectPage(docsState.recentPages[0]);
    }
  }

  function renderPagesSidebar() {
    const recentWrap = $("docs-recent-wrap");
    const recentList = $("docs-recent-list");
    const listEl = $("docs-pages-list");
    if (!listEl) return;

    const pageByName = {};
    docsState.pages.forEach((p) => {
      pageByName[p.page] = p;
    });

    const q = docsState.search.trim().toLowerCase();

    // Нещодавно редаговані (показуємо коли пошук порожній)
    if (recentWrap && recentList) {
      const validRecent = docsState.recentPages.filter((rn) => !!pageByName[rn]);
      if (!q && validRecent.length > 0) {
        recentWrap.classList.remove("hidden");
        recentList.innerHTML = validRecent
          .map((rn) => {
            const p = pageByName[rn];
            const active = docsState.selectedPage === p.page;
            return `
              <button type="button" data-pick-page="${escapeHtml(p.page)}"
                class="w-full text-left px-2.5 py-2 rounded-xl text-xs transition flex items-center justify-between gap-2 ${
                  active ? "bg-brand-600 text-white font-semibold" : "bg-white hover:bg-brand-50 text-ink-800 border border-brand-100"
                }">
                <span class="truncate">${escapeHtml(p.title)}</span>
                <span class="shrink-0 text-[10px] ${active ? "text-brand-100" : "text-ink-400"}">${p.items_count}</span>
              </button>
            `;
          })
          .join("");
      } else {
        recentWrap.classList.add("hidden");
      }
    }

    const filtered = docsState.pages.filter((p) => {
      if (!q) return true;
      return (
        p.title.toLowerCase().includes(q) ||
        p.page.toLowerCase().includes(q)
      );
    });

    if (filtered.length === 0) {
      listEl.innerHTML = `<div class="p-6 text-center text-sm text-ink-400">Сторінок за запитом «${escapeHtml(docsState.search)}» не знайдено.</div>`;
      return;
    }

    listEl.innerHTML = filtered
      .map((p) => {
        const active = docsState.selectedPage === p.page;
        return `
          <button type="button" data-pick-page="${escapeHtml(p.page)}"
            class="w-full text-left px-3 py-2.5 rounded-xl transition flex items-start justify-between gap-2 ${
              active ? "bg-brand-600 text-white" : "hover:bg-surface-100 text-ink-900"
            }">
            <div class="min-w-0">
              <div class="text-sm font-medium leading-snug truncate flex items-center gap-1.5">
                ${p.has_edits ? `<span class="w-2 h-2 rounded-full shrink-0 ${active ? "bg-white" : "bg-brand-600"}" title="Є зміни в адмінці"></span>` : ""}
                <span class="truncate">${escapeHtml(p.title)}</span>
              </div>
              <div class="text-[11px] font-mono truncate mt-0.5 ${active ? "text-brand-100" : "text-ink-400"}">${escapeHtml(p.page)}</div>
            </div>
            <span class="shrink-0 text-[11px] px-2 py-0.5 rounded-full font-medium ${
              active ? "bg-white/20 text-white" : "bg-surface-100 text-ink-500"
            }">${p.items_count}</span>
          </button>
        `;
      })
      .join("");
  }

  // ==================== ВИБІР ТА ВІДОБРАЖЕННЯ СТОРІНКИ ====================

  async function selectPage(pageName) {
    docsState.selectedPage = pageName;
    docsState.archiveOpen = false;
    docsState.itemSearch = "";
    docsState.collapsedGroups = {};
    docsState.collapsedSubs = {};
    docsState.allCollapsed = false;
    const itemSearchEl = $("docs-item-search");
    if (itemSearchEl) itemSearchEl.value = "";
    renderPagesSidebar();

    const emptyEl = $("docs-empty-selection");
    const wsEl = $("docs-workspace");
    const secContainer = $("docs-sections-container");

    if (emptyEl) emptyEl.classList.add("hidden");
    if (wsEl) {
      wsEl.classList.remove("hidden");
      if (window.innerWidth < 640) {
        wsEl.scrollIntoView({ behavior: "smooth", block: "start" });
      }
    }
    if (secContainer) {
      secContainer.innerHTML = `<div class="rounded-2xl bg-white border border-surface-200 p-8 text-center text-sm text-ink-400">Завантаження документів сторінки...</div>`;
    }

    const res = await docsApi("page", { query: "page=" + encodeURIComponent(pageName) });
    if (!res.ok) {
      toast(res.data.error || "Не вдалося відкрити сторінку.", "error");
      return;
    }

    docsState.pageData = res.data.data;
    renderWorkspace();
  }

  function applyUpdatedPageData(newData, refreshSidebar) {
    docsState.pageData = newData;
    renderWorkspace();
    if (refreshSidebar !== false) {
      loadPagesList(true);
    }
  }

  function renderWorkspace() {
    const data = docsState.pageData;
    if (!data) return;

    $("docs-page-title").textContent = data.title || data.page;
    const resetTitleBtn = $("btn-docs-reset-page-title");
    if (resetTitleBtn) {
      resetTitleBtn.classList.toggle("hidden", !data.title_modified);
      resetTitleBtn.classList.toggle("inline-flex", !!data.title_modified);
    }
    $("docs-page-file").textContent = "/" + data.page;
    const openLink = $("docs-page-open-link");
    if (openLink) openLink.href = "/" + data.page;

    const collapseAllBtn = $("btn-docs-collapse-all");
    if (collapseAllBtn) {
      collapseAllBtn.textContent = docsState.allCollapsed ? "Розгорнути всі" : "Згорнути всі";
    }

    const styleBadge = $("docs-page-style-badge");
    if (styleBadge) {
      const styleLabels = {
        cards: "Стандартні картки",
        links: "Текстові посилання",
        none: "Без блоку документів",
      };
      styleBadge.textContent = styleLabels[data.style] || "";
    }

    const hiddenCount = Array.isArray(data.hidden_html) ? data.hidden_html.length : 0;
    const hiddenSecCount = Array.isArray(data.hidden_sections) ? data.hidden_sections.length : 0;
    const archCount = Array.isArray(data.archive) ? data.archive.length : 0;
    const totalArchived = hiddenCount + hiddenSecCount + archCount;

    const badge = $("docs-archive-badge");
    if (badge) {
      badge.textContent = totalArchived;
      badge.className = totalArchived > 0
        ? "px-1.5 py-0.5 rounded-full text-[11px] bg-amber-100 text-amber-800 font-semibold"
        : "px-1.5 py-0.5 rounded-full text-[11px] bg-surface-200 text-ink-600";
    }

    renderArchivePanel();
    renderSections();
  }

  function renderArchivePanel() {
    const panel = $("docs-archive-panel");
    const content = $("docs-archive-content");
    const data = docsState.pageData;
    if (!panel || !content || !data) return;

    panel.classList.toggle("hidden", !docsState.archiveOpen);
    if (!docsState.archiveOpen) return;

    const hiddenHtml = Array.isArray(data.hidden_html) ? data.hidden_html : [];
    const hiddenSecs = Array.isArray(data.hidden_sections) ? data.hidden_sections : [];
    const archive = Array.isArray(data.archive) ? data.archive : [];

    if (hiddenHtml.length === 0 && hiddenSecs.length === 0 && archive.length === 0) {
      content.innerHTML = `<div class="text-xs text-ink-500 bg-white/80 rounded-xl p-4 border border-amber-200/70">На цій сторінці поки немає прихованих або архівних документів.</div>`;
      return;
    }

    let html = "";

    if (hiddenSecs.length > 0) {
      html += `
        <div class="space-y-1.5">
          <div class="text-xs font-semibold text-ink-700">Приховані розділи та підрозділи (${hiddenSecs.length})</div>
          ${hiddenSecs
            .map(
              (hs) => `
              <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 bg-white rounded-xl px-3.5 py-2.5 border border-amber-200/80">
                <div class="min-w-0">
                  <div class="text-sm font-medium text-ink-900 truncate">${escapeHtml(hs.title)}</div>
                  <div class="text-[11px] text-ink-400 truncate">${hs.kind === "group" ? "Розділ сайту" : "Підрозділ у «" + escapeHtml(hs.group_title || "Документація") + "»"}</div>
                </div>
                <button type="button" data-restore-hidden-sec-kind="${escapeHtml(hs.kind)}" data-restore-hidden-sec-id="${escapeHtml(hs.id)}"
                  class="shrink-0 rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-700 transition">
                  Повернути на сторінку
                </button>
              </div>
            `
            )
            .join("")}
        </div>
      `;
    }

    if (hiddenHtml.length > 0) {
      html += `
        <div class="space-y-1.5">
          <div class="text-xs font-semibold text-ink-700">Приховані документи зі сторінки (${hiddenHtml.length})</div>
          ${hiddenHtml
            .map(
              (h) => `
              <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 bg-white rounded-xl px-3.5 py-2.5 border border-amber-200/80">
                <div class="min-w-0">
                  <div class="text-sm font-medium text-ink-900 truncate">${escapeHtml(h.title)}</div>
                  <div class="text-[11px] text-ink-400 truncate">Розділ: ${escapeHtml(h.section_title)}</div>
                </div>
                <button type="button" data-restore-html-sec="${escapeHtml(h.section_id)}" data-restore-html-key="${escapeHtml(h.key)}"
                  class="shrink-0 rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-700 transition">
                  Повернути на сторінку
                </button>
              </div>
            `
            )
            .join("")}
        </div>
      `;
    }

    if (archive.length > 0) {
      const reasonMap = {
        replaced: "Замінено новим файлом",
        deleted: "Видалено",
        section_deleted: "Видалено підрозділ",
        reset: "Скинуто до оригіналу",
      };
      html += `
        <div class="space-y-1.5">
          <div class="text-xs font-semibold text-ink-700">Архів завантажених файлів (${archive.length})</div>
          ${archive
            .map(
              (a) => `
              <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 bg-white rounded-xl px-3.5 py-2.5 border border-amber-200/80">
                <div class="min-w-0">
                  <div class="text-sm font-medium text-ink-900 truncate">${escapeHtml(a.title)}</div>
                  <div class="text-[11px] text-ink-400 flex items-center gap-2 flex-wrap">
                    <span>${escapeHtml(reasonMap[a.reason] || a.reason)}</span>
                    ${a.original_name ? `<span>· ${escapeHtml(a.original_name)}</span>` : ""}
                    ${a.size ? `<span>· ${escapeHtml(formatBytes(a.size))}</span>` : ""}
                    ${a.archived_at ? `<span>· ${escapeHtml(formatShortDate(a.archived_at))}</span>` : ""}
                  </div>
                </div>
                <div class="flex items-center gap-1.5 shrink-0">
                  <button type="button" data-restore-archive="${escapeHtml(a.id)}"
                    class="rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-700 transition">
                    Відновити
                  </button>
                  <button type="button" data-purge-archive="${escapeHtml(a.id)}"
                    class="rounded-lg border border-red-200 bg-white px-2.5 py-1.5 text-xs font-medium text-red-600 hover:bg-red-50 transition" title="Видалити файл назавжди">
                    Очистити
                  </button>
                </div>
              </div>
            `
            )
            .join("")}
        </div>
      `;
    }

    content.innerHTML = html;
  }

  function getAllMoveDestinations() {
    const groups = docsState.pageData && Array.isArray(docsState.pageData.groups) ? docsState.pageData.groups : [];
    const list = [];
    groups.forEach((grp) => {
      (grp.children || []).forEach((ch) => {
        const isDirect = grp.direct_section_id && ch.id === grp.direct_section_id;
        list.push({
          id: ch.id,
          label: isDirect
            ? `${grp.title} (без підрозділу)`
            : `${grp.title} → ${ch.title}`,
        });
      });
    });
    return list;
  }

  const BTN_PRIMARY =
    "inline-flex items-center gap-1.5 rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-700 transition whitespace-nowrap";
  const BTN_SECONDARY =
    "inline-flex items-center gap-1.5 rounded-lg border border-surface-200 bg-white px-3 py-1.5 text-xs font-medium text-ink-700 hover:bg-surface-100 transition whitespace-nowrap";
  const BTN_RESET =
    "inline-flex items-center gap-1.5 rounded-lg border border-blue-200 bg-blue-50 px-3 py-1.5 text-xs font-medium text-blue-700 hover:bg-blue-100 transition whitespace-nowrap";
  const ICON_BTN_TOGGLE =
    "inline-flex items-center justify-center w-7 h-7 rounded-lg text-ink-400 hover:bg-surface-200 hover:text-ink-900 shrink-0 transition";
  const ICON_BTN_EDIT =
    "inline-flex items-center justify-center w-7 h-7 rounded-lg text-ink-400 hover:bg-surface-200 hover:text-brand-600 transition";
  const ICON_BTN_ARROW =
    "inline-flex items-center justify-center w-7 h-7 rounded-lg text-sm text-ink-500 hover:bg-surface-200 hover:text-ink-900 transition disabled:opacity-30 disabled:pointer-events-none";
  const ICON_BTN_DANGER =
    "inline-flex items-center justify-center w-7 h-7 rounded-lg text-xs text-ink-400 hover:bg-red-50 hover:text-red-600 transition";
  const ICON_BTN_RESET =
    "inline-flex items-center justify-center w-7 h-7 rounded-lg text-blue-600 hover:bg-blue-50 transition";

  const ICON_EDIT = `<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" /></svg>`;
  const ICON_HIDE = `<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21" /></svg>`;
  const ICON_RESET = `<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" /></svg>`;

  function chevronIconHtml(collapsed) {
    return `<svg class="w-4 h-4 transition-transform ${collapsed ? "-rotate-90" : ""}" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" /></svg>`;
  }

  function renderDocumentItemsHtml(sec, filterQuery, canMoveBetweenSections) {
    const allItems = Array.isArray(sec.items) ? sec.items : [];
    const q = (filterQuery || "").trim().toLowerCase();
    const items = q
      ? allItems.filter((it) => {
          return (
            String(it.title || "").toLowerCase().includes(q) ||
            String(it.original_name || "").toLowerCase().includes(q) ||
            String(it.href || "").toLowerCase().includes(q)
          );
        })
      : allItems;

    if (allItems.length === 0) {
      return `<div class="text-xs text-ink-400 py-4 text-center">Поки немає видимих документів. Перетягніть файли сюди або натисніть «+ Файл(и)».</div>`;
    }
    if (items.length === 0) {
      return `<div class="text-xs text-ink-400 py-3 text-center">Немає збігів у цьому списку.</div>`;
    }
    return items
      .map((it) => {
        const idx = allItems.indexOf(it);
        const isFirst = idx === 0;
        const isLast = idx === allItems.length - 1;
        const isAdmin = it.source === "admin";
        const isExternalLink = it.icon === "web" || /^https?:\/\//i.test(String(it.href || ""));
        const statusBadge = isAdmin
          ? `<span class="text-[11px] font-medium px-2 py-0.5 rounded-full bg-brand-50 text-brand-700">Додано</span>`
          : it.modified
          ? `<span class="text-[11px] font-medium px-2 py-0.5 rounded-full bg-blue-50 text-blue-700">Оновлено</span>`
          : "";
        const iconSvg =
          it.icon === "web"
            ? `<svg class="w-4 h-4 text-blue-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9" /></svg>`
            : `<svg class="w-4 h-4 text-brand-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z" /></svg>`;

        const previewHref =
          it.version && it.href && !/^https?:\/\//i.test(it.href)
            ? it.href + (it.href.includes("?") ? "&" : "?") + "v=" + it.version
            : it.href;

        return `
          <div class="group flex flex-col gap-3 px-4 py-3 rounded-xl border border-surface-200 bg-white hover:border-brand-200 transition">
            <div class="flex items-start justify-between gap-3 w-full min-w-0">
              <div class="flex items-start gap-2.5 flex-1 min-w-0">
                <div class="pt-0.5">${iconSvg}</div>
                <div class="flex-1 min-w-0">
                  <div class="flex items-center gap-2 flex-wrap">
                    <a href="${escapeHtml(previewHref)}" target="_blank" rel="noopener noreferrer"
                      class="text-sm font-medium text-ink-900 hover:text-brand-600 break-words leading-snug">
                      ${escapeHtml(it.title || "(без назви)")}
                    </a>
                    ${statusBadge}
                  </div>
                  <div class="text-[11px] text-ink-400 mt-1 flex items-center gap-2 flex-wrap">
                    <span class="break-all">${escapeHtml(it.original_name || it.href)}</span>
                    ${it.size ? `<span class="shrink-0">· ${escapeHtml(formatBytes(it.size))}</span>` : ""}
                  </div>
                </div>
              </div>
              <div class="flex items-center gap-0.5 shrink-0">
                <button type="button" data-edit-sec="${escapeHtml(sec.id)}" data-edit-key="${escapeHtml(it.key)}"
                  class="${ICON_BTN_EDIT}"
                  title="Перейменувати документ" aria-label="Перейменувати документ">
                  ${ICON_EDIT}
                </button>
                <button type="button" data-move-sec="${escapeHtml(sec.id)}" data-move-idx="${idx}" data-move-dir="-1"
                  ${isFirst || q ? "disabled" : ""}
                  class="${ICON_BTN_ARROW}"
                  title="Перемістити вище" aria-label="Перемістити вище">↑</button>
                <button type="button" data-move-sec="${escapeHtml(sec.id)}" data-move-idx="${idx}" data-move-dir="1"
                  ${isLast || q ? "disabled" : ""}
                  class="${ICON_BTN_ARROW}"
                  title="Перемістити нижче" aria-label="Перемістити нижче">↓</button>
                <button type="button" data-hide-sec="${escapeHtml(sec.id)}" data-hide-key="${escapeHtml(it.key)}"
                  class="${ICON_BTN_DANGER}"
                  title="${isAdmin ? "Перемістити в архів (можна відновити)" : "Приховати зі сторінки (можна відновити)"}"
                  aria-label="${isAdmin ? "Перемістити в архів" : "Приховати зі сторінки"}">
                  ${isAdmin ? "✕" : ICON_HIDE}
                </button>
              </div>
            </div>

            <div class="flex items-center gap-2 flex-wrap pt-3 border-t border-surface-100">
              <button type="button" data-replace-sec="${escapeHtml(sec.id)}" data-replace-key="${escapeHtml(it.key)}"
                class="${BTN_SECONDARY}">
                ${isExternalLink ? "Змінити посилання" : "Замінити файл"}
              </button>
              ${
                canMoveBetweenSections
                  ? `<button type="button" data-move-to-sec="${escapeHtml(sec.id)}" data-move-to-key="${escapeHtml(it.key)}"
                      class="${BTN_SECONDARY}">
                      Перемістити
                    </button>`
                  : ""
              }
              ${
                !isAdmin && it.modified
                  ? `<button type="button" data-reset-sec="${escapeHtml(sec.id)}" data-reset-key="${escapeHtml(it.key)}"
                      class="${BTN_RESET}" title="Повернути оригінальну версію з HTML">
                      Скинути
                    </button>`
                  : ""
              }
            </div>
          </div>
        `;
      })
      .join("");
  }

  function renderSections() {
    const container = $("docs-sections-container");
    const data = docsState.pageData;
    if (!container || !data) return;

    const groups = Array.isArray(data.groups) ? data.groups : [];
    const q = (docsState.itemSearch || "").trim().toLowerCase();
    const canMoveBetweenSections = getAllMoveDestinations().length > 1;

    if (groups.length === 0) {
      container.innerHTML = `
        <div class="rounded-2xl bg-white border border-dashed border-gray-300 p-8 text-center space-y-3">
          <h3 class="text-base font-semibold text-ink-900">На цій сторінці ще немає блоку документів</h3>
          <p class="text-sm text-ink-400 max-w-md mx-auto">
            Ви можете одразу завантажити файли — система автоматично створить стандартний розділ «Документація» у дизайні сайту, або створіть власний розділ із потрібним заголовком.
          </p>
          <div class="flex items-center justify-center gap-2.5 flex-wrap pt-2">
            <button type="button" data-open-upload="__auto__" data-sec-title="Документація (авто)"
              class="rounded-xl bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700 transition">
              + Завантажити файли
            </button>
            <button type="button" id="btn-docs-empty-new-sec"
              class="rounded-xl border border-surface-200 bg-white px-4 py-2 text-sm font-medium text-ink-700 hover:bg-surface-100 transition">
              + Створити новий розділ
            </button>
          </div>
        </div>
      `;
      return;
    }

    const canReorderGroups = groups.length > 1;

    container.innerHTML = groups
      .map((grp, grpIdx) => {
        const isCustomGrp = grp.source === "custom";
        const isFirstGrp = grpIdx === 0;
        const isLastGrp = grpIdx === groups.length - 1;
        const children = Array.isArray(grp.children) ? grp.children : [];
        const totalItems = children.reduce((acc, ch) => acc + ((ch.items && ch.items.length) || 0), 0);
        const canReorderChildren = children.length > 1;
        const directSecId = grp.direct_section_id || null;
        const isGrpCollapsed = !q && !!docsState.collapsedGroups[grp.id];
        const grpTitleMatches = q && String(grp.title || "").toLowerCase().includes(q);

        const childrenHtml = children
          .map((child, chIdx) => {
            const isDirectBlock = directSecId && child.id === directSecId;
            const isFirstCh = chIdx === 0;
            const isLastCh = chIdx === children.length - 1;
            const childTitleMatches = q && String(child.title || "").toLowerCase().includes(q);
            const effectiveQ = grpTitleMatches || childTitleMatches ? "" : q;

            if (q && !grpTitleMatches && !childTitleMatches) {
              const anyMatch = (child.items || []).some((it) => {
                return (
                  String(it.title || "").toLowerCase().includes(q) ||
                  String(it.original_name || "").toLowerCase().includes(q) ||
                  String(it.href || "").toLowerCase().includes(q)
                );
              });
              if (!anyMatch) return "";
            }

            if (isDirectBlock) {
              return `
                <div class="docs-section-card space-y-2.5 rounded-xl" data-drop-sec="${escapeHtml(child.id)}" data-drop-title="${escapeHtml(grp.title)}">
                  ${
                    canReorderChildren
                      ? `<div class="flex items-center justify-between gap-2 px-1">
                          <span class="text-xs text-ink-500">Документи розділу «${escapeHtml(grp.title)}» (без підрозділу) · ${(child.items || []).length}</span>
                          <div class="flex items-center gap-0.5 shrink-0">
                            <button type="button" data-move-child-grp="${escapeHtml(grp.id)}" data-move-child-idx="${chIdx}" data-move-child-dir="-1"
                              ${isFirstCh ? "disabled" : ""}
                              class="${ICON_BTN_ARROW}"
                              title="Перемістити блок вище" aria-label="Перемістити блок вище">↑</button>
                            <button type="button" data-move-child-grp="${escapeHtml(grp.id)}" data-move-child-idx="${chIdx}" data-move-child-dir="1"
                              ${isLastCh ? "disabled" : ""}
                              class="${ICON_BTN_ARROW}"
                              title="Перемістити блок нижче" aria-label="Перемістити блок нижче">↓</button>
                          </div>
                        </div>`
                      : ""
                  }
                  <div class="space-y-2.5">${renderDocumentItemsHtml(child, effectiveQ, canMoveBetweenSections)}</div>
                </div>
              `;
            }

            const isCustomSub = child.source === "custom";
            const isSubCollapsed = !q && !!docsState.collapsedSubs[child.id];
            const subItemsCount = (child.items || []).length;

            return `
              <div class="rounded-xl border border-surface-200 bg-surface-50/70 overflow-hidden docs-section-card" data-drop-sec="${escapeHtml(child.id)}" data-drop-title="${escapeHtml(child.title)}">
                <div class="px-4 py-3 bg-surface-100/70 ${isSubCollapsed ? "" : "border-b border-surface-200"} flex flex-col gap-3">
                  <div class="flex items-start justify-between gap-3">
                    <div class="flex items-start gap-2 min-w-0 flex-1">
                      <button type="button" data-toggle-sub="${escapeHtml(child.id)}"
                        class="${ICON_BTN_TOGGLE}"
                        title="${isSubCollapsed ? "Розгорнути підрозділ" : "Згорнути підрозділ"}"
                        aria-label="${isSubCollapsed ? "Розгорнути підрозділ" : "Згорнути підрозділ"}">
                        ${chevronIconHtml(isSubCollapsed)}
                      </button>
                      <div class="flex items-center gap-2 flex-wrap min-w-0 pt-0.5">
                        <h4 class="text-sm font-semibold text-ink-900 break-words leading-snug">${escapeHtml(child.title)}</h4>
                        <span class="text-[11px] font-medium px-2 py-0.5 rounded-full bg-white border border-surface-200 text-ink-500">${isCustomSub ? "Підрозділ (додано)" : "Підрозділ"}</span>
                        <span class="text-xs text-ink-400">(${subItemsCount})</span>
                        ${
                          isCustomSub && subItemsCount === 0
                            ? `<span class="text-[11px] font-medium px-2 py-0.5 rounded-full bg-amber-50 border border-amber-200 text-amber-800">Порожній — з’явиться на сайті після додавання файлу</span>`
                            : ""
                        }
                      </div>
                    </div>
                    <div class="flex items-center gap-0.5 shrink-0">
                      ${
                        isCustomSub
                          ? `<button type="button" data-edit-custom-sec="${escapeHtml(child.id)}"
                              class="${ICON_BTN_EDIT}"
                              title="Перейменувати підрозділ" aria-label="Перейменувати підрозділ">${ICON_EDIT}</button>`
                          : `<button type="button" data-rename-html-sec="${escapeHtml(child.id)}" data-cur-title="${escapeHtml(child.title)}"
                              class="${ICON_BTN_EDIT}"
                              title="Перейменувати підрозділ" aria-label="Перейменувати підрозділ">${ICON_EDIT}</button>
                             ${
                               child.title_modified
                                 ? `<button type="button" data-reset-html-sec-title="${escapeHtml(child.id)}"
                                     class="${ICON_BTN_RESET}"
                                     title="Скинути назву до оригіналу" aria-label="Скинути назву до оригіналу">${ICON_RESET}</button>`
                                 : ""
                             }`
                      }
                      ${
                        canReorderChildren
                          ? `<button type="button" data-move-child-grp="${escapeHtml(grp.id)}" data-move-child-idx="${chIdx}" data-move-child-dir="-1"
                              ${isFirstCh ? "disabled" : ""}
                              class="${ICON_BTN_ARROW}"
                              title="Перемістити підрозділ вище" aria-label="Перемістити підрозділ вище">↑</button>
                             <button type="button" data-move-child-grp="${escapeHtml(grp.id)}" data-move-child-idx="${chIdx}" data-move-child-dir="1"
                              ${isLastCh ? "disabled" : ""}
                              class="${ICON_BTN_ARROW}"
                              title="Перемістити підрозділ нижче" aria-label="Перемістити підрозділ нижче">↓</button>`
                          : ""
                      }
                      ${
                        isCustomSub
                          ? `<button type="button" data-delete-custom-sec="${escapeHtml(child.id)}" data-delete-kind="sub"
                              class="${ICON_BTN_DANGER}"
                              title="Видалити підрозділ" aria-label="Видалити підрозділ">✕</button>`
                          : `<button type="button" data-hide-html-sec="${escapeHtml(child.id)}" data-cur-title="${escapeHtml(child.title)}"
                              class="${ICON_BTN_DANGER}"
                              title="Приховати підрозділ зі сторінки" aria-label="Приховати підрозділ зі сторінки">${ICON_HIDE}</button>`
                      }
                    </div>
                  </div>
                  <div class="flex items-center gap-2 flex-wrap pt-3 border-t border-surface-200/70">
                    <button type="button" data-open-upload="${escapeHtml(child.id)}" data-sec-title="${escapeHtml(child.title)}"
                      class="${BTN_PRIMARY}">
                      + Файл(и)
                    </button>
                    <button type="button" data-open-link="${escapeHtml(child.id)}" data-sec-title="${escapeHtml(child.title)}"
                      class="${BTN_SECONDARY}">
                      + Посилання
                    </button>
                  </div>
                </div>
                ${isSubCollapsed ? "" : `<div class="p-3 space-y-2.5">${renderDocumentItemsHtml(child, effectiveQ, canMoveBetweenSections)}</div>`}
              </div>
            `;
          })
          .filter(Boolean)
          .join("");

        if (q && !grpTitleMatches && !childrenHtml) {
          return "";
        }

        return `
          <div class="rounded-2xl bg-white border border-surface-200 overflow-hidden shadow-sm">
            <!-- Шапка великого Розділу -->
            <div class="px-4 sm:px-5 py-3.5 bg-surface-50 ${isGrpCollapsed ? "" : "border-b border-surface-200"} flex flex-col gap-3">
              <div class="flex items-start justify-between gap-3">
                <div class="flex items-start gap-2 min-w-0 flex-1">
                  <button type="button" data-toggle-grp="${escapeHtml(grp.id)}"
                    class="${ICON_BTN_TOGGLE}"
                    title="${isGrpCollapsed ? "Розгорнути розділ" : "Згорнути розділ"}"
                    aria-label="${isGrpCollapsed ? "Розгорнути розділ" : "Згорнути розділ"}">
                    ${chevronIconHtml(isGrpCollapsed)}
                  </button>
                  <div class="flex items-center gap-2 flex-wrap min-w-0 pt-0.5">
                    <h3 class="text-base font-bold text-ink-900 break-words leading-snug">${escapeHtml(grp.title)}</h3>
                    <span class="text-[11px] font-medium px-2 py-0.5 rounded-full ${isCustomGrp ? "bg-brand-50 text-brand-700" : "bg-surface-200/80 text-ink-500"}">${isCustomGrp ? "Розділ (додано)" : "Розділ сайту"}</span>
                    <span class="text-xs text-ink-400">(${totalItems})</span>
                    ${
                      isCustomGrp && totalItems === 0
                        ? `<span class="text-[11px] font-medium px-2 py-0.5 rounded-full bg-amber-50 border border-amber-200 text-amber-800">Порожній — з’явиться на сайті після додавання файлу</span>`
                        : ""
                    }
                  </div>
                </div>
                <div class="flex items-center gap-0.5 shrink-0">
                  ${
                    isCustomGrp
                      ? `<button type="button" data-edit-custom-sec="${escapeHtml(grp.id)}"
                          class="${ICON_BTN_EDIT}"
                          title="Перейменувати розділ" aria-label="Перейменувати розділ">${ICON_EDIT}</button>`
                      : `<button type="button" data-rename-html-grp="${escapeHtml(grp.id)}" data-cur-title="${escapeHtml(grp.title)}"
                          class="${ICON_BTN_EDIT}"
                          title="Перейменувати розділ" aria-label="Перейменувати розділ">${ICON_EDIT}</button>
                         ${
                           grp.title_modified
                             ? `<button type="button" data-reset-html-grp-title="${escapeHtml(grp.id)}"
                                 class="${ICON_BTN_RESET}"
                                 title="Скинути назву до оригіналу" aria-label="Скинути назву до оригіналу">${ICON_RESET}</button>`
                             : ""
                         }`
                  }
                  ${
                    canReorderGroups
                      ? `<button type="button" data-move-group-idx="${grpIdx}" data-move-group-dir="-1"
                          ${isFirstGrp ? "disabled" : ""}
                          class="${ICON_BTN_ARROW}"
                          title="Перемістити весь розділ вище" aria-label="Перемістити весь розділ вище">↑</button>
                         <button type="button" data-move-group-idx="${grpIdx}" data-move-group-dir="1"
                          ${isLastGrp ? "disabled" : ""}
                          class="${ICON_BTN_ARROW}"
                          title="Перемістити весь розділ нижче" aria-label="Перемістити весь розділ нижче">↓</button>`
                      : ""
                  }
                  ${
                    isCustomGrp
                      ? `<button type="button" data-delete-custom-sec="${escapeHtml(grp.id)}" data-delete-kind="main"
                          class="${ICON_BTN_DANGER}"
                          title="Видалити розділ" aria-label="Видалити розділ">✕</button>`
                      : `<button type="button" data-hide-html-grp="${escapeHtml(grp.id)}" data-cur-title="${escapeHtml(grp.title)}"
                          class="${ICON_BTN_DANGER}"
                          title="Приховати розділ зі сторінки" aria-label="Приховати розділ зі сторінки">${ICON_HIDE}</button>`
                  }
                </div>
              </div>
              <div class="flex items-center gap-2 flex-wrap pt-3 border-t border-surface-200/70">
                ${
                  directSecId
                    ? `
                      <button type="button" data-open-upload="${escapeHtml(directSecId)}" data-sec-title="${escapeHtml(grp.title)}"
                        class="${BTN_PRIMARY}">
                        + Файл(и)
                      </button>
                      <button type="button" data-open-link="${escapeHtml(directSecId)}" data-sec-title="${escapeHtml(grp.title)}"
                        class="${BTN_SECONDARY}">
                        + Посилання
                      </button>
                    `
                    : ""
                }
                <button type="button" data-add-sub-in-group="${escapeHtml(grp.id)}" data-grp-title="${escapeHtml(grp.title)}"
                  class="${BTN_SECONDARY}">
                  + Підрозділ
                </button>
              </div>
            </div>

            <!-- Спільна підложка Розділу: його прямі файли + вкладені підрозділи -->
            ${isGrpCollapsed ? "" : `<div class="p-4 space-y-3">${childrenHtml}</div>`}
          </div>
        `;
      })
      .filter(Boolean)
      .join("") || `<div class="rounded-2xl bg-white border border-surface-200 p-8 text-center text-sm text-ink-400">За запитом «${escapeHtml(docsState.itemSearch)}» нічого не знайдено.</div>`;
  }

  function findItemInPage(sectionId, itemKey) {
    if (!docsState.pageData || !Array.isArray(docsState.pageData.sections)) return null;
    const sec = docsState.pageData.sections.find((s) => s.id === sectionId);
    if (!sec) return null;
    const item = (sec.items || []).find((it) => it.key === itemKey);
    return item ? { sec, item } : null;
  }

  // ==================== МОДАЛКА ЗАВАНТАЖЕННЯ (1 АБО КІЛЬКА ФАЙЛІВ) ====================

  function openUploadModal(sectionId, sectionTitle, initialFiles) {
    docsState.uploadSectionId = sectionId;
    docsState.uploadQueue = [];
    $("docs-upload-target-label").textContent = `Розділ: ${sectionTitle || "Документація"}`;
    $("docs-upload-input").value = "";
    $("docs-upload-position").value = "top";
    $("docs-upload-icon").value = "file";
    showBoxError("docs-upload-error", "");

    if (initialFiles && initialFiles.length > 0) {
      addFilesToUploadQueue(initialFiles);
    } else {
      renderUploadQueue();
    }
    openModal("docs-upload-modal");
  }

  function addFilesToUploadQueue(fileList) {
    const arr = Array.from(fileList || []);
    arr.forEach((f) => {
      docsState.uploadQueue.push({
        file: f,
        title: suggestTitleFromFile(f.name),
      });
    });
    renderUploadQueue();
  }

  function renderUploadQueue() {
    const qEl = $("docs-upload-queue");
    const submitBtn = $("docs-upload-submit");
    if (!qEl) return;

    if (docsState.uploadQueue.length === 0) {
      qEl.innerHTML = "";
      if (submitBtn) submitBtn.textContent = "Завантажити";
      return;
    }

    if (submitBtn) {
      submitBtn.textContent =
        docsState.uploadQueue.length === 1
          ? "Завантажити 1 файл"
          : `Завантажити всі (${docsState.uploadQueue.length})`;
    }

    qEl.innerHTML = docsState.uploadQueue
      .map(
        (entry, idx) => `
        <div class="rounded-xl border border-surface-200 bg-surface-50 p-3 flex flex-col sm:flex-row sm:items-center gap-2.5">
          <div class="flex-1 min-w-0 space-y-1">
            <input type="text" data-queue-title="${idx}" value="${escapeHtml(entry.title)}"
              placeholder="Назва документа на сайті"
              class="w-full rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm focus:border-brand-600 focus:outline-none" />
            <div class="text-[11px] text-ink-400 truncate">
              Файл: ${escapeHtml(entry.file.name)} · ${escapeHtml(formatBytes(entry.file.size))}
            </div>
          </div>
          <button type="button" data-queue-remove="${idx}"
            class="self-end sm:self-center rounded-lg border border-red-200 bg-white px-2.5 py-1.5 text-xs text-red-600 hover:bg-red-50">
            Прибрати
          </button>
        </div>
      `
      )
      .join("");
  }

  // ==================== ОБРОБНИКИ ПОДІЙ ====================

  function bindEvents() {
    // Пошук сторінок
    const searchEl = $("docs-page-search");
    if (searchEl) {
      searchEl.addEventListener("input", (e) => {
        docsState.search = e.target.value;
        renderPagesSidebar();
      });
    }

    // Клік по сторінці в сайдбарі (у списку або в нещодавніх)
    const tabPanel = $("tab-panel-docs");
    if (tabPanel) {
      tabPanel.addEventListener("click", async (e) => {
        const pickBtn = e.target.closest("[data-pick-page]");
        if (pickBtn) {
          selectPage(pickBtn.dataset.pickPage);
          return;
        }

        const openUp = e.target.closest("[data-open-upload]");
        if (openUp) {
          openUploadModal(openUp.dataset.openUpload, openUp.dataset.secTitle);
          return;
        }

        const openLn = e.target.closest("[data-open-link]");
        if (openLn) {
          docsState.linkSectionId = openLn.dataset.openLink;
          $("docs-link-target-label").textContent = `Розділ: ${openLn.dataset.secTitle || "Документація"}`;
          $("docs-link-title").value = "";
          $("docs-link-url").value = "";
          $("docs-link-position").value = "top";
          $("docs-link-icon").value = "web";
          showBoxError("docs-link-error", "");
          openModal("docs-link-modal");
          return;
        }

        if (e.target.closest("#btn-docs-empty-new-sec")) {
          openSectionModal("create", null, "main", "", "");
          return;
        }

        const addSubBtn = e.target.closest("[data-add-sub-in-group]");
        if (addSubBtn) {
          openSectionModal("create", null, "sub", addSubBtn.dataset.addSubInGroup, addSubBtn.dataset.grpTitle);
          return;
        }

        // Переміщення великого Розділу вгору / вниз (group_order)
        const moveGrpBtn = e.target.closest("[data-move-group-idx]");
        if (moveGrpBtn && !moveGrpBtn.disabled) {
          const grps = docsState.pageData && Array.isArray(docsState.pageData.groups) ? docsState.pageData.groups : [];
          const idx = parseInt(moveGrpBtn.dataset.moveGroupIdx, 10);
          const dir = parseInt(moveGrpBtn.dataset.moveGroupDir, 10);
          const newIdx = idx + dir;
          if (newIdx < 0 || newIdx >= grps.length) return;
          const ids = grps.map((g) => g.id);
          const tmp = ids[idx];
          ids[idx] = ids[newIdx];
          ids[newIdx] = tmp;

          const res = await docsApi("reorder_groups", {
            method: "POST",
            json: { page: docsState.selectedPage, order: ids },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data, false);
            toast("Порядок розділів оновлено.");
          } else {
            toast(res.data.error || "Не вдалося змінити порядок розділів.", "error");
          }
          return;
        }

        // Переміщення підрозділу / блоку всередині батьківського Розділу (section_order)
        const moveChildBtn = e.target.closest("[data-move-child-grp]");
        if (moveChildBtn && !moveChildBtn.disabled) {
          const grps = docsState.pageData && Array.isArray(docsState.pageData.groups) ? docsState.pageData.groups : [];
          const grpId = moveChildBtn.dataset.moveChildGrp;
          const idx = parseInt(moveChildBtn.dataset.moveChildIdx, 10);
          const dir = parseInt(moveChildBtn.dataset.moveChildDir, 10);
          const grp = grps.find((g) => g.id === grpId);
          if (!grp || !Array.isArray(grp.children)) return;
          const newIdx = idx + dir;
          if (newIdx < 0 || newIdx >= grp.children.length) return;

          // Міняємо місцями сусідів усередині цієї групи та формуємо повний плоский порядок section_order
          const allOrder = [];
          grps.forEach((g) => {
            const chIds = (g.children || []).map((c) => c.id);
            if (g.id === grpId) {
              const tmp = chIds[idx];
              chIds[idx] = chIds[newIdx];
              chIds[newIdx] = tmp;
            }
            chIds.forEach((id) => allOrder.push(id));
          });

          const res = await docsApi("reorder_sections", {
            method: "POST",
            json: { page: docsState.selectedPage, order: allOrder },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data, false);
            toast("Порядок підрозділів оновлено.");
          } else {
            toast(res.data.error || "Не вдалося змінити порядок підрозділів.", "error");
          }
          return;
        }

        // Переміщення вгору / вниз
        const moveBtn = e.target.closest("[data-move-sec]");
        if (moveBtn && !moveBtn.disabled) {
          const secId = moveBtn.dataset.moveSec;
          const idx = parseInt(moveBtn.dataset.moveIdx, 10);
          const dir = parseInt(moveBtn.dataset.moveDir, 10);
          const sec = (docsState.pageData.sections || []).find((s) => s.id === secId);
          if (!sec || !Array.isArray(sec.items)) return;
          const newIdx = idx + dir;
          if (newIdx < 0 || newIdx >= sec.items.length) return;
          const keys = sec.items.map((it) => it.key);
          const tmp = keys[idx];
          keys[idx] = keys[newIdx];
          keys[newIdx] = tmp;

          const res = await docsApi("reorder", {
            method: "POST",
            json: { page: docsState.selectedPage, section_id: secId, order: keys },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data, false);
            toast("Порядок документів оновлено.");
          } else {
            toast(res.data.error || "Не вдалося змінити порядок.", "error");
          }
          return;
        }

        // Редагування назви/посилання (URL доступний для будь-якого документа!)
        const editBtn = e.target.closest("[data-edit-sec]");
        if (editBtn) {
          const found = findItemInPage(editBtn.dataset.editSec, editBtn.dataset.editKey);
          if (!found) return;
          docsState.editTarget = { sectionId: found.sec.id, item: found.item };
          $("docs-edit-title").value = found.item.title || "";
          $("docs-edit-icon").value = found.item.icon === "web" ? "web" : "file";
          const urlWrap = $("docs-edit-url-wrap");
          const urlInput = $("docs-edit-url");
          if (urlWrap && urlInput) {
            urlWrap.classList.remove("hidden");
            urlInput.value = found.item.href || "";
          }
          showBoxError("docs-edit-error", "");
          openModal("docs-edit-modal");
          return;
        }

        // Переміщення документа в інший розділ/підрозділ
        const moveToBtn = e.target.closest("[data-move-to-sec]");
        if (moveToBtn) {
          const found = findItemInPage(moveToBtn.dataset.moveToSec, moveToBtn.dataset.moveToKey);
          if (!found) return;
          const dests = getAllMoveDestinations().filter((d) => d.id !== found.sec.id);
          if (dests.length === 0) return;
          docsState.moveTarget = { fromSectionId: found.sec.id, item: found.item };
          $("docs-move-item-title").textContent = found.item.title || "";
          $("docs-move-target").innerHTML = dests
            .map((d) => `<option value="${escapeHtml(d.id)}">${escapeHtml(d.label)}</option>`)
            .join("");
          showBoxError("docs-move-error", "");
          openModal("docs-move-modal");
          return;
        }

        // Згортання / розгортання Розділу або Підрозділу
        const togGrp = e.target.closest("[data-toggle-grp]");
        if (togGrp) {
          const gid = togGrp.dataset.toggleGrp;
          docsState.collapsedGroups[gid] = !docsState.collapsedGroups[gid];
          renderSections();
          return;
        }
        const togSub = e.target.closest("[data-toggle-sub]");
        if (togSub) {
          const sid = togSub.dataset.toggleSub;
          docsState.collapsedSubs[sid] = !docsState.collapsedSubs[sid];
          renderSections();
          return;
        }

        // Перейменування / скидання / приховування HTML-розділів і HTML-підрозділів
        const renHtmlGrp = e.target.closest("[data-rename-html-grp]");
        if (renHtmlGrp) {
          openSectionModal("rename_html_group", { id: renHtmlGrp.dataset.renameHtmlGrp, title: renHtmlGrp.dataset.curTitle }, "main");
          return;
        }
        const rstHtmlGrp = e.target.closest("[data-reset-html-grp-title]");
        if (rstHtmlGrp) {
          const res = await docsApi("update_html_group", {
            method: "POST",
            json: { page: docsState.selectedPage, group_id: rstHtmlGrp.dataset.resetHtmlGrpTitle, reset_title: true },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data);
            toast("Повернуто оригінальну назву розділу.");
          } else {
            toast(res.data.error || "Помилка скидання назви.", "error");
          }
          return;
        }
        const hideHtmlGrp = e.target.closest("[data-hide-html-grp]");
        if (hideHtmlGrp) {
          if (!confirm(`Приховати розділ «${hideHtmlGrp.dataset.curTitle}» разом з усіма його документами? Його можна повернути в 1 клік з «Архів / Приховані».`)) return;
          const res = await docsApi("update_html_group", {
            method: "POST",
            json: { page: docsState.selectedPage, group_id: hideHtmlGrp.dataset.hideHtmlGrp, hidden: true },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data);
            toast("Розділ приховано (можна повернути в «Архів / Приховані»).");
          } else {
            toast(res.data.error || "Помилка приховування розділу.", "error");
          }
          return;
        }
        const renHtmlSec = e.target.closest("[data-rename-html-sec]");
        if (renHtmlSec) {
          openSectionModal("rename_html_section", { id: renHtmlSec.dataset.renameHtmlSec, title: renHtmlSec.dataset.curTitle }, "sub");
          return;
        }
        const rstHtmlSec = e.target.closest("[data-reset-html-sec-title]");
        if (rstHtmlSec) {
          const res = await docsApi("update_html_section", {
            method: "POST",
            json: { page: docsState.selectedPage, section_id: rstHtmlSec.dataset.resetHtmlSecTitle, reset_title: true },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data);
            toast("Повернуто оригінальну назву підрозділу.");
          } else {
            toast(res.data.error || "Помилка скидання назви.", "error");
          }
          return;
        }
        const hideHtmlSec = e.target.closest("[data-hide-html-sec]");
        if (hideHtmlSec) {
          if (!confirm(`Приховати підрозділ «${hideHtmlSec.dataset.curTitle}»? Його можна повернути в 1 клік з «Архів / Приховані».`)) return;
          const res = await docsApi("update_html_section", {
            method: "POST",
            json: { page: docsState.selectedPage, section_id: hideHtmlSec.dataset.hideHtmlSec, hidden: true },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data);
            toast("Підрозділ приховано (можна повернути в «Архів / Приховані»).");
          } else {
            toast(res.data.error || "Помилка приховування підрозділу.", "error");
          }
          return;
        }
        const restHiddenSec = e.target.closest("[data-restore-hidden-sec-kind]");
        if (restHiddenSec) {
          const kind = restHiddenSec.dataset.restoreHiddenSecKind;
          const sid = restHiddenSec.dataset.restoreHiddenSecId;
          const res = await docsApi(kind === "group" ? "update_html_group" : "update_html_section", {
            method: "POST",
            json: kind === "group"
              ? { page: docsState.selectedPage, group_id: sid, hidden: false }
              : { page: docsState.selectedPage, section_id: sid, hidden: false },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data);
            toast(kind === "group" ? "Розділ повернуто на сторінку." : "Підрозділ повернуто на сторінку.");
          } else {
            toast(res.data.error || "Помилка відновлення.", "error");
          }
          return;
        }

        // Заміна файлу
        const repBtn = e.target.closest("[data-replace-sec]");
        if (repBtn) {
          const found = findItemInPage(repBtn.dataset.replaceSec, repBtn.dataset.replaceKey);
          if (!found) return;
          docsState.replaceTarget = { sectionId: found.sec.id, item: found.item };
          $("docs-replace-file").value = "";
          $("docs-replace-title").value = found.item.title || "";
          showBoxError("docs-replace-error", "");
          openModal("docs-replace-modal");
          return;
        }

        // Скинути HTML-пункт до оригіналу
        const resetBtn = e.target.closest("[data-reset-sec]");
        if (resetBtn) {
          if (!confirm("Повернути цьому документу оригінальну назву та файл зі сторінки? Замінений файл збережеться в архіві.")) return;
          const res = await docsApi("reset_html_item", {
            method: "POST",
            json: {
              page: docsState.selectedPage,
              section_id: resetBtn.dataset.resetSec,
              item_key: resetBtn.dataset.resetKey,
            },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data);
            toast("Повернуто оригінальний документ.");
          } else {
            toast(res.data.error || "Помилка скидання.", "error");
          }
          return;
        }

        // Приховати / в архів
        const hideBtn = e.target.closest("[data-hide-sec]");
        if (hideBtn) {
          const secId = hideBtn.dataset.hideSec;
          const key = hideBtn.dataset.hideKey;
          const res = await docsApi("hide_item", {
            method: "POST",
            json: { page: docsState.selectedPage, section_id: secId, item_key: key },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data);
            toast("Документ прибрано зі сторінки (можна відновити в «Архів / Приховані»).");
          } else {
            toast(res.data.error || "Не вдалося прибрати документ.", "error");
          }
          return;
        }

        // Відновити прихований HTML-документ
        const restHtml = e.target.closest("[data-restore-html-sec]");
        if (restHtml) {
          const res = await docsApi("restore_html_item", {
            method: "POST",
            json: {
              page: docsState.selectedPage,
              section_id: restHtml.dataset.restoreHtmlSec,
              item_key: restHtml.dataset.restoreHtmlKey,
            },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data);
            toast("Документ повернуто на сторінку.");
          } else {
            toast(res.data.error || "Помилка відновлення.", "error");
          }
          return;
        }

        // Відновити з архіву
        const restArch = e.target.closest("[data-restore-archive]");
        if (restArch) {
          const res = await docsApi("restore_archive", {
            method: "POST",
            json: { page: docsState.selectedPage, archive_id: restArch.dataset.restoreArchive },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data);
            toast("Файл відновлено з архіву на сторінку.");
          } else {
            toast(res.data.error || "Помилка відновлення файлу.", "error");
          }
          return;
        }

        // Очистити з архіву назавжди
        const purgeArch = e.target.closest("[data-purge-archive]");
        if (purgeArch) {
          if (!confirm("Видалити цей архівний файл із сервера назавжди? Відновити його буде неможливо.")) return;
          const res = await docsApi("purge_archive", {
            method: "POST",
            json: { page: docsState.selectedPage, archive_id: purgeArch.dataset.purgeArchive },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data);
            toast("Архівний файл очищено.");
          } else {
            toast(res.data.error || "Помилка очищення.", "error");
          }
          return;
        }

        // Редагувати власний підрозділ
        const editSec = e.target.closest("[data-edit-custom-sec]");
        if (editSec) {
          const sec = (docsState.pageData.sections || []).find((s) => s.id === editSec.dataset.editCustomSec);
          if (sec) openSectionModal("edit", sec);
          return;
        }

        // Видалити власний розділ або підрозділ (з коректним текстом підтвердження)
        const delSec = e.target.closest("[data-delete-custom-sec]");
        if (delSec) {
          const isMainDel = delSec.dataset.deleteKind === "main";
          const msg = isMainDel
            ? "Видалити цей розділ разом з усіма його підрозділами? Усі завантажені файли безпечно перейдуть в «Архів»."
            : "Видалити цей підрозділ? Усі завантажені в нього файли безпечно перейдуть в «Архів».";
          if (!confirm(msg)) return;
          const res = await docsApi("delete_section", {
            method: "POST",
            json: { page: docsState.selectedPage, section_id: delSec.dataset.deleteCustomSec },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data);
            toast(isMainDel ? "Розділ видалено (файли збережено в архіві)." : "Підрозділ видалено (файли збережено в архіві).");
          } else {
            toast(res.data.error || "Помилка видалення.", "error");
          }
          return;
        }
      });

      // Drag & Drop файлів прямо на картку розділу
      tabPanel.addEventListener("dragover", (e) => {
        const card = e.target.closest(".docs-section-card");
        if (!card) return;
        e.preventDefault();
        card.classList.add("ring-2", "ring-brand-500");
      });
      tabPanel.addEventListener("dragleave", (e) => {
        const card = e.target.closest(".docs-section-card");
        if (!card) return;
        card.classList.remove("ring-2", "ring-brand-500");
      });
      tabPanel.addEventListener("drop", (e) => {
        const card = e.target.closest(".docs-section-card");
        if (!card) return;
        e.preventDefault();
        card.classList.remove("ring-2", "ring-brand-500");
        if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
          openUploadModal(card.dataset.dropSec, card.dataset.dropTitle, e.dataTransfer.files);
        }
      });
    }

    // Кнопки шапки робочої області
    const btnNewSec = $("btn-docs-new-section");
    if (btnNewSec) btnNewSec.addEventListener("click", () => openSectionModal("create", null, "main", ""));

    const btnRenamePage = $("btn-docs-rename-page");
    if (btnRenamePage) {
      btnRenamePage.addEventListener("click", () => {
        if (!docsState.pageData) return;
        openSectionModal("rename_page", { id: docsState.selectedPage, title: docsState.pageData.title }, "main");
      });
    }

    const btnResetPageTitle = $("btn-docs-reset-page-title");
    if (btnResetPageTitle) {
      btnResetPageTitle.addEventListener("click", async () => {
        const res = await docsApi("update_page_title", {
          method: "POST",
          json: { page: docsState.selectedPage, title: "" },
        });
        if (res.ok) {
          applyUpdatedPageData(res.data.data);
          toast("Повернуто оригінальний заголовок сторінки.");
        } else {
          toast(res.data.error || "Помилка скидання заголовка.", "error");
        }
      });
    }

    const btnCollapseAll = $("btn-docs-collapse-all");
    if (btnCollapseAll) {
      btnCollapseAll.addEventListener("click", () => {
        const groups = docsState.pageData && Array.isArray(docsState.pageData.groups) ? docsState.pageData.groups : [];
        docsState.allCollapsed = !docsState.allCollapsed;
        groups.forEach((g) => {
          docsState.collapsedGroups[g.id] = docsState.allCollapsed;
          (g.children || []).forEach((ch) => {
            docsState.collapsedSubs[ch.id] = docsState.allCollapsed;
          });
        });
        btnCollapseAll.textContent = docsState.allCollapsed ? "Розгорнути всі" : "Згорнути всі";
        renderSections();
      });
    }

    const itemSearchEl = $("docs-item-search");
    if (itemSearchEl) {
      itemSearchEl.addEventListener("input", (e) => {
        docsState.itemSearch = e.target.value;
        renderSections();
      });
    }

    // Форма переміщення документа між розділами
    const moveForm = $("docs-move-form");
    if (moveForm) {
      moveForm.addEventListener("submit", async (e) => {
        e.preventDefault();
        if (!docsState.moveTarget) return;
        showBoxError("docs-move-error", "");
        const btn = $("docs-move-submit");
        btn.disabled = true;

        const res = await docsApi("move_item", {
          method: "POST",
          json: {
            page: docsState.selectedPage,
            from_section_id: docsState.moveTarget.fromSectionId,
            item_key: docsState.moveTarget.item.key,
            to_section_id: $("docs-move-target").value,
          },
        });
        btn.disabled = false;

        if (!res.ok) {
          showBoxError("docs-move-error", res.data.error || "Помилка переміщення.");
          return;
        }
        closeModal("docs-move-modal");
        applyUpdatedPageData(res.data.data);
        toast("Документ переміщено!");
      });
    }

    const btnArch = $("btn-docs-toggle-archive");
    if (btnArch) {
      btnArch.addEventListener("click", () => {
        docsState.archiveOpen = !docsState.archiveOpen;
        renderArchivePanel();
      });
    }
    const btnCloseArch = $("btn-docs-close-archive");
    if (btnCloseArch) {
      btnCloseArch.addEventListener("click", () => {
        docsState.archiveOpen = false;
        renderArchivePanel();
      });
    }

    // Закриття всіх модалок документів
    document.querySelectorAll("[data-close-modal]").forEach((btn) => {
      btn.addEventListener("click", () => closeModal(btn.dataset.closeModal));
    });

    // Dropzone у модалці завантаження
    const dz = $("docs-upload-dropzone");
    const upInput = $("docs-upload-input");
    if (dz && upInput) {
      dz.addEventListener("click", () => upInput.click());
      dz.addEventListener("dragover", (e) => {
        e.preventDefault();
        dz.classList.add("border-brand-600", "bg-brand-50");
      });
      dz.addEventListener("dragleave", () => {
        dz.classList.remove("border-brand-600", "bg-brand-50");
      });
      dz.addEventListener("drop", (e) => {
        e.preventDefault();
        dz.classList.remove("border-brand-600", "bg-brand-50");
        if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
          addFilesToUploadQueue(e.dataTransfer.files);
        }
      });
      upInput.addEventListener("change", () => {
        if (upInput.files && upInput.files.length > 0) {
          addFilesToUploadQueue(upInput.files);
          upInput.value = "";
        }
      });
    }

    // Редагування назв і видалення в черзі завантаження
    const qEl = $("docs-upload-queue");
    if (qEl) {
      qEl.addEventListener("input", (e) => {
        const inp = e.target.closest("[data-queue-title]");
        if (inp) {
          const i = parseInt(inp.dataset.queueTitle, 10);
          if (docsState.uploadQueue[i]) docsState.uploadQueue[i].title = inp.value;
        }
      });
      qEl.addEventListener("click", (e) => {
        const rm = e.target.closest("[data-queue-remove]");
        if (rm) {
          const i = parseInt(rm.dataset.queueRemove, 10);
          docsState.uploadQueue.splice(i, 1);
          renderUploadQueue();
        }
      });
    }

    // Відправка форми завантаження файлів
    const upForm = $("docs-upload-form");
    if (upForm) {
      upForm.addEventListener("submit", async (e) => {
        e.preventDefault();
        showBoxError("docs-upload-error", "");
        if (docsState.uploadQueue.length === 0) {
          showBoxError("docs-upload-error", "Оберіть або перетягніть хоча б один файл.");
          return;
        }

        const btn = $("docs-upload-submit");
        btn.disabled = true;
        const origText = btn.textContent;
        btn.textContent = "Завантаження...";

        const fd = new FormData();
        fd.append("page", docsState.selectedPage);
        fd.append("section_id", docsState.uploadSectionId);
        fd.append("position", $("docs-upload-position").value);
        fd.append("icon", $("docs-upload-icon").value);
        docsState.uploadQueue.forEach((entry) => {
          fd.append("files[]", entry.file);
          fd.append("titles[]", entry.title.trim());
        });

        const res = await docsApi("upload", { method: "POST", formData: fd });
        btn.disabled = false;
        btn.textContent = origText;

        if (!res.ok) {
          showBoxError("docs-upload-error", res.data.error || "Помилка завантаження.");
          return;
        }

        closeModal("docs-upload-modal");
        applyUpdatedPageData(res.data.data);
        const cnt = res.data.uploaded_count || docsState.uploadQueue.length;
        toast(cnt === 1 ? "Документ завантажено на сторінку!" : `Завантажено файлів: ${cnt}!`);
      });
    }

    // Форма додавання посилання
    const linkForm = $("docs-link-form");
    if (linkForm) {
      linkForm.addEventListener("submit", async (e) => {
        e.preventDefault();
        showBoxError("docs-link-error", "");
        const btn = $("docs-link-submit");
        btn.disabled = true;

        const res = await docsApi("add_link", {
          method: "POST",
          json: {
            page: docsState.selectedPage,
            section_id: docsState.linkSectionId,
            title: $("docs-link-title").value.trim(),
            url: $("docs-link-url").value.trim(),
            position: $("docs-link-position").value,
            icon: $("docs-link-icon").value,
          },
        });
        btn.disabled = false;

        if (!res.ok) {
          showBoxError("docs-link-error", res.data.error || "Помилка додавання посилання.");
          return;
        }
        closeModal("docs-link-modal");
        applyUpdatedPageData(res.data.data);
        toast("Посилання додано на сторінку.");
      });
    }

    // Форма редагування документа
    const editForm = $("docs-edit-form");
    if (editForm) {
      editForm.addEventListener("submit", async (e) => {
        e.preventDefault();
        if (!docsState.editTarget) return;
        showBoxError("docs-edit-error", "");
        const btn = $("docs-edit-submit");
        btn.disabled = true;

        const payload = {
          page: docsState.selectedPage,
          section_id: docsState.editTarget.sectionId,
          item_key: docsState.editTarget.item.key,
          title: $("docs-edit-title").value.trim(),
          icon: $("docs-edit-icon").value,
        };
        const urlWrap = $("docs-edit-url-wrap");
        if (urlWrap && !urlWrap.classList.contains("hidden")) {
          const u = $("docs-edit-url").value.trim();
          if (u && u !== docsState.editTarget.item.href) {
            payload.url = u;
          }
        }

        const res = await docsApi("update_item", { method: "POST", json: payload });
        btn.disabled = false;

        if (!res.ok) {
          showBoxError("docs-edit-error", res.data.error || "Помилка збереження.");
          return;
        }
        closeModal("docs-edit-modal");
        applyUpdatedPageData(res.data.data);
        toast("Зміни збережено.");
      });
    }

    // Форма заміни файлу
    const repForm = $("docs-replace-form");
    if (repForm) {
      repForm.addEventListener("submit", async (e) => {
        e.preventDefault();
        if (!docsState.replaceTarget) return;
        showBoxError("docs-replace-error", "");
        const fileInp = $("docs-replace-file");
        if (!fileInp.files || fileInp.files.length === 0) {
          showBoxError("docs-replace-error", "Оберіть новий файл.");
          return;
        }
        const btn = $("docs-replace-submit");
        btn.disabled = true;
        btn.textContent = "Завантаження...";

        const fd = new FormData();
        fd.append("page", docsState.selectedPage);
        fd.append("section_id", docsState.replaceTarget.sectionId);
        fd.append("item_key", docsState.replaceTarget.item.key);
        fd.append("title", $("docs-replace-title").value.trim());
        fd.append("file", fileInp.files[0]);

        const res = await docsApi("replace_file", { method: "POST", formData: fd });
        btn.disabled = false;
        btn.textContent = "Замінити файл";

        if (!res.ok) {
          showBoxError("docs-replace-error", res.data.error || "Помилка заміни файлу.");
          return;
        }
        closeModal("docs-replace-modal");
        applyUpdatedPageData(res.data.data);
        toast("Файл успішно замінено!");
      });
    }

    // Форма створення/редагування розділу, підрозділу або заголовка сторінки
    const secForm = $("docs-section-form");
    if (secForm) {
      secForm.addEventListener("submit", async (e) => {
        e.preventDefault();
        showBoxError("docs-section-error", "");
        const btn = $("docs-section-submit");
        btn.disabled = true;

        const mode = docsState.sectionModalMode;
        const titleVal = $("docs-section-title").value.trim();
        let res;

        if (mode === "rename_page") {
          res = await docsApi("update_page_title", {
            method: "POST",
            json: { page: docsState.selectedPage, title: titleVal },
          });
        } else if (mode === "rename_html_group") {
          res = await docsApi("update_html_group", {
            method: "POST",
            json: { page: docsState.selectedPage, group_id: docsState.sectionEditId, title: titleVal },
          });
        } else if (mode === "rename_html_section") {
          res = await docsApi("update_html_section", {
            method: "POST",
            json: { page: docsState.selectedPage, section_id: docsState.sectionEditId, title: titleVal },
          });
        } else {
          const isEdit = mode === "edit";
          const headingStyle = docsState.sectionHeadingStyle || "main";
          const payload = {
            page: docsState.selectedPage,
            title: titleVal,
            heading_style: headingStyle,
          };
          if (isEdit) {
            payload.section_id = docsState.sectionEditId;
          } else if (headingStyle === "sub") {
            payload.parent_group_id = docsState.sectionParentGroupId;
          } else {
            payload.position = $("docs-section-position").value;
          }
          res = await docsApi(isEdit ? "update_section" : "create_section", {
            method: "POST",
            json: payload,
          });
        }

        btn.disabled = false;

        if (!res.ok) {
          showBoxError("docs-section-error", res.data.error || "Помилка збереження.");
          return;
        }
        closeModal("docs-section-modal");
        applyUpdatedPageData(res.data.data);
        if (mode === "rename_page") toast("Заголовок сторінки оновлено.");
        else if (mode === "rename_html_group" || mode === "rename_html_section" || mode === "edit") toast("Назву оновлено.");
        else toast(docsState.sectionHeadingStyle === "sub" ? "Новий підрозділ додано." : "Новий розділ створено.");
      });
    }
  }

  function openSectionModal(mode, secObj, defaultStyle, parentGroupId, parentGroupTitle) {
    docsState.sectionModalMode = mode;
    docsState.sectionEditId = secObj ? secObj.id : "";
    const styleVal = secObj && secObj.heading_style ? secObj.heading_style : (defaultStyle || "main");
    docsState.sectionHeadingStyle = styleVal;
    docsState.sectionParentGroupId = parentGroupId || "";
    const isSub = styleVal === "sub";

    const titleMap = {
      rename_page: "Змінити заголовок сторінки (H1)",
      rename_html_group: "Перейменувати розділ",
      rename_html_section: "Перейменувати підрозділ",
      edit: isSub ? "Перейменувати підрозділ" : "Перейменувати розділ",
      create: isSub ? "Новий підрозділ" : "Новий розділ",
    };
    $("docs-section-modal-title").textContent = titleMap[mode] || "Розділ";

    const subEl = $("docs-section-modal-subtitle");
    if (subEl) {
      if (mode === "create" && isSub && parentGroupTitle) {
        subEl.textContent = `Усередині розділу «${parentGroupTitle}»`;
        subEl.classList.remove("hidden");
      } else {
        subEl.textContent = "";
        subEl.classList.add("hidden");
      }
    }

    $("docs-section-title").value = secObj ? secObj.title : "";
    $("docs-section-position").value = secObj ? (secObj.position || "top") : "top";

    const posWrap = $("docs-section-position-wrap");
    if (posWrap) {
      posWrap.classList.toggle("hidden", mode !== "create" || isSub);
    }

    showBoxError("docs-section-error", "");
    openModal("docs-section-modal");
  }

  bindEvents();

  window.VSP_DOCS = {
    onTabOpen: function () {
      if (!docsState.loaded) {
        loadPagesList(false);
      }
    },
    reload: function () {
      loadPagesList(true);
    },
  };
})();
