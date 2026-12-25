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
    // Стан модалок
    uploadSectionId: "",
    uploadQueue: [], // [{ file, title }]
    linkSectionId: "",
    editTarget: null, // { sectionId, item }
    replaceTarget: null, // { sectionId, item }
    sectionModalMode: "create", // 'create' | 'edit'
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
    $("docs-page-file").textContent = "/" + data.page;
    const openLink = $("docs-page-open-link");
    if (openLink) openLink.href = "/" + data.page;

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
    const archCount = Array.isArray(data.archive) ? data.archive.length : 0;
    const totalArchived = hiddenCount + archCount;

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
    const archive = Array.isArray(data.archive) ? data.archive : [];

    if (hiddenHtml.length === 0 && archive.length === 0) {
      content.innerHTML = `<div class="text-xs text-ink-500 bg-white/80 rounded-xl p-4 border border-amber-200/70">На цій сторінці поки немає прихованих або архівних документів.</div>`;
      return;
    }

    let html = "";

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

  function renderDocumentItemsHtml(sec) {
    const items = Array.isArray(sec.items) ? sec.items : [];
    if (items.length === 0) {
      return `<div class="text-xs text-ink-400 py-4 text-center">Поки немає видимих документів. Перетягніть файли сюди або натисніть «+ Файл(и)».</div>`;
    }
    return items
      .map((it, idx) => {
        const isFirst = idx === 0;
        const isLast = idx === items.length - 1;
        const isAdmin = it.source === "admin";
        const statusBadge = isAdmin
          ? `<span class="text-[10px] px-1.5 py-0.5 rounded bg-brand-50 text-brand-700 font-medium">Додано</span>`
          : it.modified
          ? `<span class="text-[10px] px-1.5 py-0.5 rounded bg-blue-50 text-blue-700 font-medium">Оновлено</span>`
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
          <div class="group flex flex-col gap-2.5 px-3.5 py-3 rounded-xl border border-surface-200 bg-white hover:border-brand-200 transition">
            <div class="flex items-start gap-2.5 w-full min-w-0">
              <div class="flex flex-col gap-0.5 shrink-0 pt-0.5">
                <button type="button" data-move-sec="${escapeHtml(sec.id)}" data-move-idx="${idx}" data-move-dir="-1"
                  ${isFirst ? "disabled" : ""}
                  class="w-6 h-5 rounded border border-surface-200 bg-white text-[10px] text-ink-500 hover:text-brand-600 hover:border-brand-300 disabled:opacity-30" title="Підняти вище">▲</button>
                <button type="button" data-move-sec="${escapeHtml(sec.id)}" data-move-idx="${idx}" data-move-dir="1"
                  ${isLast ? "disabled" : ""}
                  class="w-6 h-5 rounded border border-surface-200 bg-white text-[10px] text-ink-500 hover:text-brand-600 hover:border-brand-300 disabled:opacity-30" title="Опустити нижче">▼</button>
              </div>
              <div class="pt-0.5">${iconSvg}</div>
              <div class="flex-1 min-w-0">
                <div class="flex items-center gap-1.5 flex-wrap">
                  <a href="${escapeHtml(previewHref)}" target="_blank" rel="noopener noreferrer"
                    class="text-sm font-medium text-ink-900 hover:text-brand-600 break-words leading-snug">
                    ${escapeHtml(it.title || "(без назви)")}
                  </a>
                  ${statusBadge}
                </div>
                <div class="text-[11px] text-ink-400 mt-0.5 flex items-center gap-2 flex-wrap">
                  <span class="break-all">${escapeHtml(it.original_name || it.href)}</span>
                  ${it.size ? `<span class="shrink-0">· ${escapeHtml(formatBytes(it.size))}</span>` : ""}
                </div>
              </div>
            </div>

            <div class="flex items-center gap-1.5 flex-wrap pl-8 pt-1.5 border-t border-surface-100">
              <button type="button" data-edit-sec="${escapeHtml(sec.id)}" data-edit-key="${escapeHtml(it.key)}"
                class="rounded-lg border border-surface-200 bg-white px-2.5 py-1.5 text-xs font-medium text-ink-700 hover:bg-surface-100 transition">
                Назва
              </button>
              <button type="button" data-replace-sec="${escapeHtml(sec.id)}" data-replace-key="${escapeHtml(it.key)}"
                class="rounded-lg border border-brand-200 bg-brand-50/70 px-2.5 py-1.5 text-xs font-medium text-brand-700 hover:bg-brand-100 transition">
                Замінити файл
              </button>
              ${
                !isAdmin && it.modified
                  ? `<button type="button" data-reset-sec="${escapeHtml(sec.id)}" data-reset-key="${escapeHtml(it.key)}"
                      class="rounded-lg border border-blue-200 bg-blue-50 px-2.5 py-1.5 text-xs font-medium text-blue-700 hover:bg-blue-100 transition" title="Повернути оригінальну версію з HTML">
                      Скинути
                    </button>`
                  : ""
              }
              <button type="button" data-hide-sec="${escapeHtml(sec.id)}" data-hide-key="${escapeHtml(it.key)}"
                class="rounded-lg border border-red-200 bg-white px-2.5 py-1.5 text-xs font-medium text-red-600 hover:bg-red-50 transition"
                title="${isAdmin ? "Перемістити в архів (можна відновити)" : "Приховати зі сторінки (можна відновити)"}">
                ${isAdmin ? "В архів" : "Приховати"}
              </button>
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

        const childrenHtml = children
          .map((child, chIdx) => {
            const isDirectBlock = directSecId && child.id === directSecId;
            const isFirstCh = chIdx === 0;
            const isLastCh = chIdx === children.length - 1;

            // Прямі файли самого Розділу — відображаються напряму на спільній підложці (без зайвої вкладеної рамки)
            if (isDirectBlock) {
              return `
                <div class="docs-section-card space-y-2 rounded-xl" data-drop-sec="${escapeHtml(child.id)}" data-drop-title="${escapeHtml(grp.title)}">
                  ${
                    canReorderChildren
                      ? `<div class="flex items-center justify-between gap-2 px-1 pt-0.5">
                          <span class="text-[11px] font-medium uppercase tracking-wide text-ink-400">Основні документи розділу (${(child.items || []).length})</span>
                          <div class="flex items-center gap-1">
                            <button type="button" data-move-child-grp="${escapeHtml(grp.id)}" data-move-child-idx="${chIdx}" data-move-child-dir="-1"
                              ${isFirstCh ? "disabled" : ""}
                              class="px-2 py-0.5 rounded border border-surface-200 bg-white text-[10px] text-ink-500 hover:text-brand-600 disabled:opacity-30" title="Підняти блок вище">▲</button>
                            <button type="button" data-move-child-grp="${escapeHtml(grp.id)}" data-move-child-idx="${chIdx}" data-move-child-dir="1"
                              ${isLastCh ? "disabled" : ""}
                              class="px-2 py-0.5 rounded border border-surface-200 bg-white text-[10px] text-ink-500 hover:text-brand-600 disabled:opacity-30" title="Опустити блок нижче">▼</button>
                          </div>
                        </div>`
                      : ""
                  }
                  <div class="space-y-2">${renderDocumentItemsHtml(child)}</div>
                </div>
              `;
            }

            // Вкладений Підрозділ усередині спільної підложки Розділу (БЕЗ кнопки "+ Підрозділ"!)
            const isCustomSub = child.source === "custom";
            return `
              <div class="rounded-xl border border-surface-200 border-l-4 border-l-brand-400 bg-surface-50/70 overflow-hidden docs-section-card" data-drop-sec="${escapeHtml(child.id)}" data-drop-title="${escapeHtml(child.title)}">
                <div class="px-3.5 py-2.5 bg-surface-100/70 border-b border-surface-200 flex flex-col gap-2">
                  <div class="flex items-center gap-2 min-w-0">
                    ${
                      canReorderChildren
                        ? `<div class="flex flex-col gap-0.5 shrink-0">
                            <button type="button" data-move-child-grp="${escapeHtml(grp.id)}" data-move-child-idx="${chIdx}" data-move-child-dir="-1"
                              ${isFirstCh ? "disabled" : ""}
                              class="w-6 h-5 rounded border border-surface-200 bg-white text-[10px] text-ink-500 hover:text-brand-600 hover:border-brand-300 disabled:opacity-30" title="Перемістити підрозділ вище">▲</button>
                            <button type="button" data-move-child-grp="${escapeHtml(grp.id)}" data-move-child-idx="${chIdx}" data-move-child-dir="1"
                              ${isLastCh ? "disabled" : ""}
                              class="w-6 h-5 rounded border border-surface-200 bg-white text-[10px] text-ink-500 hover:text-brand-600 hover:border-brand-300 disabled:opacity-30" title="Перемістити підрозділ нижче">▼</button>
                          </div>`
                        : ""
                    }
                    <div class="flex items-center gap-2 flex-wrap min-w-0">
                      <span class="text-brand-600 font-bold text-sm leading-none">↳</span>
                      <h4 class="text-sm font-semibold text-ink-800 break-words">${escapeHtml(child.title)}</h4>
                      <span class="text-[10px] px-2 py-0.5 rounded-full bg-white border border-surface-200 text-ink-500">${isCustomSub ? "Доданий підрозділ" : "Підрозділ"}</span>
                      <span class="text-xs text-ink-400">(${(child.items || []).length})</span>
                    </div>
                  </div>
                  <div class="flex items-center gap-1.5 flex-wrap ${canReorderChildren ? "pl-8" : ""}">
                    <button type="button" data-open-upload="${escapeHtml(child.id)}" data-sec-title="${escapeHtml(child.title)}"
                      class="rounded-lg bg-brand-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-brand-700 transition">
                      + Файл(и)
                    </button>
                    <button type="button" data-open-link="${escapeHtml(child.id)}" data-sec-title="${escapeHtml(child.title)}"
                      class="rounded-lg border border-surface-200 bg-white px-2.5 py-1 text-xs font-medium text-ink-700 hover:bg-surface-100 transition">
                      + Посилання
                    </button>
                    ${
                      isCustomSub
                        ? `
                          <button type="button" data-edit-custom-sec="${escapeHtml(child.id)}"
                            class="rounded-lg border border-surface-200 bg-white px-2.5 py-1 text-xs font-medium text-ink-600 hover:bg-surface-100 transition">
                            Перейменувати
                          </button>
                          <button type="button" data-delete-custom-sec="${escapeHtml(child.id)}"
                            class="rounded-lg border border-red-200 bg-white px-2.5 py-1 text-xs font-medium text-red-600 hover:bg-red-50 transition">
                            Видалити
                          </button>
                        `
                        : ""
                    }
                  </div>
                </div>
                <div class="p-3 space-y-2">${renderDocumentItemsHtml(child)}</div>
              </div>
            `;
          })
          .join("");

        return `
          <div class="rounded-2xl bg-white border border-surface-200 overflow-hidden shadow-sm">
            <!-- Шапка великого Розділу -->
            <div class="px-4 sm:px-5 py-4 bg-surface-50 border-b border-surface-200 flex flex-col gap-2.5">
              <div class="flex items-center gap-2.5 min-w-0">
                ${
                  canReorderGroups
                    ? `<div class="flex flex-col gap-0.5 shrink-0">
                        <button type="button" data-move-group-idx="${grpIdx}" data-move-group-dir="-1"
                          ${isFirstGrp ? "disabled" : ""}
                          class="w-6 h-5 rounded border border-surface-200 bg-white text-[10px] text-ink-500 hover:text-brand-600 hover:border-brand-300 disabled:opacity-30" title="Перемістити весь розділ вище">▲</button>
                        <button type="button" data-move-group-idx="${grpIdx}" data-move-group-dir="1"
                          ${isLastGrp ? "disabled" : ""}
                          class="w-6 h-5 rounded border border-surface-200 bg-white text-[10px] text-ink-500 hover:text-brand-600 hover:border-brand-300 disabled:opacity-30" title="Перемістити весь розділ нижче">▼</button>
                      </div>`
                    : ""
                }
                <div class="flex items-center gap-2 flex-wrap min-w-0">
                  <h3 class="text-base font-bold text-ink-900 break-words leading-snug">${escapeHtml(grp.title)}</h3>
                  <span class="text-[11px] px-2 py-0.5 rounded-full ${isCustomGrp ? "bg-brand-50 text-brand-700" : "bg-surface-200/80 text-ink-600"}">${isCustomGrp ? "Власний розділ" : "Розділ сайту"}</span>
                  <span class="text-xs text-ink-400">(${totalItems})</span>
                </div>
              </div>
              <div class="flex items-center gap-1.5 flex-wrap ${canReorderGroups ? "pl-8" : ""}">
                ${
                  directSecId
                    ? `
                      <button type="button" data-open-upload="${escapeHtml(directSecId)}" data-sec-title="${escapeHtml(grp.title)}"
                        class="rounded-xl bg-brand-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-700 transition">
                        + Файл(и)
                      </button>
                      <button type="button" data-open-link="${escapeHtml(directSecId)}" data-sec-title="${escapeHtml(grp.title)}"
                        class="rounded-xl border border-surface-200 bg-white px-3 py-1.5 text-xs font-medium text-ink-700 hover:bg-surface-100 transition">
                        + Посилання
                      </button>
                    `
                    : ""
                }
                <button type="button" data-add-sub-in-group="${escapeHtml(grp.id)}" data-grp-title="${escapeHtml(grp.title)}"
                  class="rounded-xl border border-brand-200 bg-brand-50/80 px-3 py-1.5 text-xs font-semibold text-brand-700 hover:bg-brand-100 transition">
                  + Підрозділ
                </button>
                ${
                  isCustomGrp
                    ? `
                      <button type="button" data-edit-custom-sec="${escapeHtml(grp.id)}"
                        class="rounded-xl border border-surface-200 bg-white px-2.5 py-1.5 text-xs font-medium text-ink-600 hover:bg-surface-100 transition">
                        Перейменувати
                      </button>
                      <button type="button" data-delete-custom-sec="${escapeHtml(grp.id)}"
                        class="rounded-xl border border-red-200 bg-white px-2.5 py-1.5 text-xs font-medium text-red-600 hover:bg-red-50 transition">
                        Видалити
                      </button>
                    `
                    : ""
                }
              </div>
            </div>

            <!-- Спільна підложка Розділу: його прямі файли + вкладені підрозділи -->
            <div class="p-4 space-y-4">
              ${childrenHtml}
            </div>
          </div>
        `;
      })
      .join("");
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

        // Редагування назви/посилання
        const editBtn = e.target.closest("[data-edit-sec]");
        if (editBtn) {
          const found = findItemInPage(editBtn.dataset.editSec, editBtn.dataset.editKey);
          if (!found) return;
          docsState.editTarget = { sectionId: found.sec.id, item: found.item };
          $("docs-edit-title").value = found.item.title || "";
          $("docs-edit-icon").value = found.item.icon === "web" ? "web" : "file";
          const urlWrap = $("docs-edit-url-wrap");
          const urlInput = $("docs-edit-url");
          const canEditUrl = found.item.kind === "link" || found.item.source === "html";
          if (urlWrap && urlInput) {
            urlWrap.classList.toggle("hidden", !canEditUrl);
            urlInput.value = found.item.href || "";
          }
          showBoxError("docs-edit-error", "");
          openModal("docs-edit-modal");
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

        // Видалити власний підрозділ
        const delSec = e.target.closest("[data-delete-custom-sec]");
        if (delSec) {
          if (!confirm("Видалити цей підрозділ? Усі завантажені в нього файли безпечно перейдуть в «Архів».")) return;
          const res = await docsApi("delete_section", {
            method: "POST",
            json: { page: docsState.selectedPage, section_id: delSec.dataset.deleteCustomSec },
          });
          if (res.ok) {
            applyUpdatedPageData(res.data.data);
            toast("Підрозділ видалено (файли збережено в архіві).");
          } else {
            toast(res.data.error || "Помилка видалення підрозділу.", "error");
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

    // Форма створення/редагування розділу або підрозділу
    const secForm = $("docs-section-form");
    if (secForm) {
      secForm.addEventListener("submit", async (e) => {
        e.preventDefault();
        showBoxError("docs-section-error", "");
        const btn = $("docs-section-submit");
        btn.disabled = true;

        const isEdit = docsState.sectionModalMode === "edit";
        const headingStyle = docsState.sectionHeadingStyle || "main";
        const payload = {
          page: docsState.selectedPage,
          title: $("docs-section-title").value.trim(),
          heading_style: headingStyle,
        };
        if (isEdit) {
          payload.section_id = docsState.sectionEditId;
        } else if (headingStyle === "sub") {
          payload.parent_group_id = docsState.sectionParentGroupId;
        } else {
          payload.position = $("docs-section-position").value;
        }

        const res = await docsApi(isEdit ? "update_section" : "create_section", {
          method: "POST",
          json: payload,
        });
        btn.disabled = false;

        if (!res.ok) {
          showBoxError("docs-section-error", res.data.error || "Помилка збереження.");
          return;
        }
        closeModal("docs-section-modal");
        applyUpdatedPageData(res.data.data);
        toast(isEdit ? "Назву оновлено." : (headingStyle === "sub" ? "Новий підрозділ додано." : "Новий розділ створено."));
      });
    }
  }

  function openSectionModal(mode, secObj, defaultStyle, parentGroupId, parentGroupTitle) {
    docsState.sectionModalMode = mode;
    docsState.sectionEditId = secObj ? secObj.id : "";
    const styleVal = secObj ? (secObj.heading_style || "main") : (defaultStyle || "main");
    docsState.sectionHeadingStyle = styleVal;
    docsState.sectionParentGroupId = parentGroupId || "";
    const isSub = styleVal === "sub";

    $("docs-section-modal-title").textContent =
      mode === "edit"
        ? (isSub ? "Перейменувати підрозділ" : "Перейменувати розділ")
        : (isSub ? "Новий підрозділ" : "Новий розділ");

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
      posWrap.classList.toggle("hidden", mode === "edit" || isSub);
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
