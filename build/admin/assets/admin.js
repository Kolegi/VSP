(function () {
  "use strict";

  let uidCounter = 1;
  const nextUid = () => "b_" + uidCounter++;

  const state = {
    csrf: window.VSP_BOOT ? window.VSP_BOOT.csrf : "",
    authenticated: window.VSP_BOOT ? !!window.VSP_BOOT.authenticated : false,
    user: window.VSP_BOOT ? window.VSP_BOOT.user : "",
    today: window.VSP_BOOT ? window.VSP_BOOT.today : new Date().toISOString().slice(0, 10),
    items: [],
    filter: "all",
    search: "",
    activeTab: "news",
    // Режим форми: 'photos' | 'article'
    editorMode: "photos",
    // Фото в швидкому режимі: { kind: 'existing'|'new', url?, thumb?, file?, previewUrl?, name?, size? }
    editorPhotos: [],
    // Блоки конструктора:
    //  { uid, type: 'text', html }
    //  { uid, type: 'image', photo: PhotoObj|null, caption }
    //  { uid, type: 'gallery', photos: PhotoObj[], caption }
    blocks: [],
    // Окрема обкладинка для статті (null = автоматично перше фото)
    customCover: null,
    dragIndex: null,
    deleteTargetId: null,
    slugTimer: null,
    systemInfoDirty: true,
  };

  const $ = (id) => document.getElementById(id);

  // ==================== УТИЛІТИ ====================

  function escapeHtml(str) {
    return String(str || "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  function formatDateUk(dateStr) {
    if (!dateStr) return "";
    const parts = String(dateStr).split("-");
    if (parts.length !== 3) return dateStr;
    const months = [
      "січня", "лютого", "березня", "квітня", "травня", "червня",
      "липня", "серпня", "вересня", "жовтня", "листопада", "грудня",
    ];
    const m = parseInt(parts[1], 10) - 1;
    const d = parseInt(parts[2], 10);
    return `${d} ${months[m] || parts[1]} ${parts[0]}`;
  }

  function isoToDisplayDate(isoStr) {
    if (!isoStr) return "";
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(isoStr).trim());
    if (!m) return String(isoStr);
    return `${m[3]}.${m[2]}.${m[1]}`;
  }

  function parseDisplayDateToIso(inputStr) {
    const s = String(inputStr || "").trim();
    let d, m, y;
    let match = /^(\d{1,2})[.\-\/\s](\d{1,2})[.\-\/\s](\d{4})$/.exec(s);
    if (match) {
      d = parseInt(match[1], 10);
      m = parseInt(match[2], 10);
      y = parseInt(match[3], 10);
    } else {
      match = /^(\d{4})-(\d{1,2})-(\d{1,2})$/.exec(s);
      if (!match) return null;
      y = parseInt(match[1], 10);
      m = parseInt(match[2], 10);
      d = parseInt(match[3], 10);
    }
    if (y < 1990 || y > 2100 || m < 1 || m > 12 || d < 1 || d > 31) return null;
    const dt = new Date(y, m - 1, d);
    if (dt.getFullYear() !== y || dt.getMonth() !== m - 1 || dt.getDate() !== d) return null;
    return `${String(y).padStart(4, "0")}-${String(m).padStart(2, "0")}-${String(d).padStart(2, "0")}`;
  }

  function setNewsDateIso(isoStr) {
    const iso = isoStr || state.today;
    $("news-date").value = iso;
    const disp = $("news-date-display");
    if (disp) {
      disp.value = isoToDisplayDate(iso);
      disp.classList.remove("border-red-400");
    }
  }

  function formatBytes(bytes) {
    if (!bytes || bytes < 1024) return (bytes || 0) + " Б";
    if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(0) + " КБ";
    return (bytes / (1024 * 1024)).toFixed(1) + " МБ";
  }

  function isValidImageFile(file) {
    const allowed = ["image/jpeg", "image/png", "image/webp", "image/gif"];
    return allowed.includes(file.type) || /\.(jpe?g|png|webp|gif)$/i.test(file.name);
  }

  function makeNewPhotoObj(file) {
    return {
      kind: "new",
      file,
      previewUrl: URL.createObjectURL(file),
      name: file.name,
      size: file.size,
    };
  }

  function makeExistingPhotoObj(img) {
    return {
      kind: "existing",
      url: img.url,
      thumb: img.thumb || img.url,
      name: (img.url || "").split("/").pop(),
    };
  }

  function photoSrc(photo) {
    if (!photo) return "";
    return photo.kind === "existing" ? (photo.thumb || photo.url) : photo.previewUrl;
  }

  function revokePhotoObj(photo) {
    if (photo && photo.kind === "new" && photo.previewUrl) {
      URL.revokeObjectURL(photo.previewUrl);
    }
  }

  function showToast(message, type = "success", linkUrl = null, linkLabel = "Відкрити ↗") {
    const container = $("toast-container");
    if (!container) return;

    const toast = document.createElement("div");
    const isErr = type === "error";
    toast.className =
      "rounded-xl px-4 py-3 shadow-lg border text-sm flex items-center justify-between gap-3 transition-all " +
      (isErr
        ? "bg-red-50 border-red-200 text-red-800"
        : "bg-ink-900 border-ink-700 text-white");

    const textSpan = document.createElement("span");
    textSpan.textContent = message;
    toast.appendChild(textSpan);

    if (linkUrl) {
      const a = document.createElement("a");
      a.href = linkUrl;
      a.target = "_blank";
      a.className = "shrink-0 font-semibold text-brand-500 hover:underline";
      a.textContent = linkLabel;
      toast.appendChild(a);
    }

    container.appendChild(toast);
    setTimeout(() => {
      toast.style.opacity = "0";
      toast.style.transform = "translateY(8px)";
      setTimeout(() => toast.remove(), 220);
    }, 4500);
  }

  async function apiFetch(action, options = {}) {
    const headers = Object.assign({}, options.headers || {});
    if (state.csrf) {
      headers["X-CSRF-Token"] = state.csrf;
    }

    const res = await fetch(`./api.php?action=${encodeURIComponent(action)}`, Object.assign({}, options, { headers }));
    let data = {};
    try {
      data = await res.json();
    } catch (_) {
      data = { ok: false, error: "Неочікувана відповідь сервера (HTTP " + res.status + ")." };
    }

    if (res.status === 401 && action !== "login" && action !== "me") {
      state.authenticated = false;
      renderAuthViews();
      showToast("Сесію завершено. Увійдіть повторно.", "error");
    }

    return { ok: res.ok && data.ok !== false, status: res.status, data };
  }

  // ==================== АВТОРИЗАЦІЯ ====================

  function renderAuthViews() {
    $("login-view").classList.toggle("hidden", state.authenticated);
    $("login-view").classList.toggle("flex", !state.authenticated);
    $("app-view").classList.toggle("hidden", !state.authenticated);
  }

  $("toggle-login-pass").addEventListener("click", () => {
    const inp = $("login-password");
    inp.type = inp.type === "password" ? "text" : "password";
  });

  $("login-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const errBox = $("login-error");
    const btn = $("login-submit");
    errBox.classList.add("hidden");
    btn.disabled = true;
    btn.textContent = "Перевірка...";

    const username = $("login-username").value.trim();
    const password = $("login-password").value;

    const res = await apiFetch("login", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ username, password, csrf: state.csrf }),
    });

    btn.disabled = false;
    btn.textContent = "Увійти в панель";

    if (!res.ok) {
      errBox.textContent = res.data.error || "Помилка входу.";
      errBox.classList.remove("hidden");
      return;
    }

    state.authenticated = true;
    state.csrf = res.data.csrf || state.csrf;
    state.user = res.data.user || username;
    $("sys-user").textContent = state.user;
    $("login-password").value = "";
    renderAuthViews();
    loadNewsList();
  });

  $("btn-logout").addEventListener("click", async () => {
    await apiFetch("logout", { method: "POST" });
    state.authenticated = false;
    state.items = [];
    window.location.reload();
  });

  // ==================== НАВІГАЦІЯ ВКЛАДКАМИ ====================

  function switchTab(tabName) {
    state.activeTab = tabName;
    ["news", "docs", "guide", "settings"].forEach((t) => {
      const panel = $(`tab-panel-${t}`);
      if (panel) panel.classList.toggle("hidden", t !== tabName);
    });

    document.querySelectorAll(".nav-tab").forEach((btn) => {
      const active = btn.dataset.tab === tabName;
      btn.classList.toggle("bg-white", active);
      btn.classList.toggle("text-ink-900", active);
      btn.classList.toggle("shadow-sm", active);
      btn.classList.toggle("text-ink-500", !active);
    });

    document.querySelectorAll(".nav-tab-mobile").forEach((btn) => {
      const active = btn.dataset.tab === tabName;
      btn.classList.toggle("bg-brand-50", active);
      btn.classList.toggle("text-brand-700", active);
      btn.classList.toggle("text-ink-500", !active);
    });

    if (tabName === "docs" && window.VSP_DOCS && typeof window.VSP_DOCS.onTabOpen === "function") {
      window.VSP_DOCS.onTabOpen();
    }

    if (tabName === "settings" && state.systemInfoDirty) {
      loadSystemInfo();
    }
  }

  window.VSP_ADMIN_BRIDGE = {
    getCsrf: () => state.csrf,
    setCsrf: (c) => {
      if (c) state.csrf = c;
    },
    showToast: (msg, type) => showToast(msg, type),
  };

  async function loadSystemInfo() {
    $("sys-size").textContent = "Підрахунок...";
    const res = await apiFetch("system_info");
    if (!res.ok) {
      $("sys-size").textContent = "—";
      return;
    }

    const info = res.data.info || {};
    $("sys-php").textContent = info.php_version || "—";
    $("sys-gd").textContent = info.gd_enabled ? "Увімкнено" : "Вимкнено";
    $("sys-gd").className = "font-medium " + (info.gd_enabled ? "text-brand-600" : "text-red-600");
    $("sys-size").textContent = (info.uploads_mb ?? 0) + " МБ";
    const backupsCount = Number(info.backups_count || 0);
    $("sys-backup").textContent =
      backupsCount > 0
        ? `Активний (${backupsCount} копій у data/backups/)`
        : info.has_backup
        ? "Активний (news.backup.json)"
        : "Створиться при першому збереженні";
    state.systemInfoDirty = false;
  }

  document.querySelectorAll("[data-tab]").forEach((btn) => {
    btn.addEventListener("click", () => switchTab(btn.dataset.tab));
  });

  // ==================== СПИСОК НОВИН ====================

  async function loadNewsList() {
    const res = await apiFetch("list");
    if (!res.ok) {
      showToast(res.data.error || "Не вдалося завантажити список новин.", "error");
      return;
    }

    state.items = Array.isArray(res.data.items) ? res.data.items : [];
    const stats = res.data.stats || {};

    $("tab-news-count").textContent = stats.total ?? state.items.length;
    $("stat-total").textContent = stats.total ?? 0;
    $("stat-published").textContent = stats.published ?? 0;
    $("stat-drafts").textContent = stats.drafts ?? 0;
    $("stat-images").textContent = stats.images ?? 0;
    state.systemInfoDirty = true;

    renderNewsGrid();
  }

  function getFilteredItems() {
    const q = state.search.trim().toLowerCase();
    return state.items.filter((item) => {
      const st = item.status === "draft" ? "draft" : "published";
      if (state.filter !== "all" && st !== state.filter) return false;
      if (!q) return true;
      const hay = [item.title, item.slug, item.date, item.excerpt, item.content_html]
        .join(" ")
        .toLowerCase();
      return hay.includes(q);
    });
  }

  function renderNewsGrid() {
    const listEl = $("news-list");
    const emptyEl = $("news-empty");
    const filtered = getFilteredItems();

    listEl.innerHTML = "";

    if (filtered.length === 0) {
      emptyEl.classList.remove("hidden");
      if (state.items.length > 0) {
        emptyEl.querySelector("h3").textContent = "Нічого не знайдено";
        emptyEl.querySelector("p").textContent = "Спробуйте змінити пошуковий запит або фільтр статусу.";
        $("btn-empty-add").classList.add("hidden");
      } else {
        emptyEl.querySelector("h3").textContent = "Ще немає новин у новій панелі";
        emptyEl.querySelector("p").textContent =
          "Натисніть кнопку нижче, щоб завантажити першу новину. Усі попередні архівні новини на сайті залишаються на місці й автоматично показуються після нових.";
        $("btn-empty-add").classList.remove("hidden");
      }
      return;
    }

    emptyEl.classList.add("hidden");

    filtered.forEach((item) => {
      const images = Array.isArray(item.images) ? item.images : [];
      const coverObj = item.cover || images[0] || null;
      const cover = coverObj ? (coverObj.thumb || coverObj.url) : "";
      const isDraft = item.status === "draft";
      const hasTitle = Boolean(item.title && item.title.trim());
      const isArticle =
        item.mode === "article" ||
        (Array.isArray(item.blocks) && item.blocks.length > 0) ||
        Boolean(item.content_html && item.content_html.trim());
      const viewUrl = `/news-item.php?id=${encodeURIComponent(item.slug)}${isDraft ? "&preview=1" : ""}`;

      const card = document.createElement("article");
      card.className = "rounded-2xl bg-white border border-surface-200 overflow-hidden flex flex-col hover:shadow-md transition";
      card.innerHTML = `
        <div class="relative aspect-[16/10] bg-surface-100 overflow-hidden">
          ${
            cover
              ? `<img src="${escapeHtml(cover)}" alt="${escapeHtml(item.title || "Новина")}" loading="lazy" class="w-full h-full object-cover" />`
              : `<div class="w-full h-full flex items-center justify-center text-xs text-ink-400">Текстова стаття</div>`
          }
          <div class="absolute top-2.5 left-2.5 flex items-center gap-1.5">
            <span class="px-2.5 py-1 rounded-full text-[11px] font-semibold shadow-sm ${
              isDraft ? "bg-amber-100 text-amber-800" : "bg-brand-600 text-white"
            }">
              ${isDraft ? "Чернетка" : "Опубліковано"}
            </span>
            ${
              isArticle
                ? `<span class="px-2 py-1 rounded-full text-[11px] font-medium bg-white/90 text-ink-700 shadow-sm">Стаття</span>`
                : ""
            }
          </div>
          ${
            images.length > 0
              ? `<div class="absolute bottom-2.5 right-2.5 px-2 py-0.5 rounded-lg bg-black/65 text-white text-[11px] font-medium">${images.length} фото</div>`
              : ""
          }
        </div>

        <div class="p-4 flex-1 flex flex-col">
          <div class="flex items-center justify-between gap-2 text-xs text-ink-400 mb-1.5">
            <span>${escapeHtml(formatDateUk(item.date))}</span>
            <span class="truncate max-w-[55%] font-mono text-[11px]" title="${escapeHtml(item.slug)}">${escapeHtml(item.slug)}</span>
          </div>

          <h3 class="text-sm font-semibold ${hasTitle ? "text-ink-900" : "text-ink-400 italic"} line-clamp-2">
            ${hasTitle ? escapeHtml(item.title) : "Новина-картинка (без заголовка)"}
          </h3>

          ${
            item.excerpt
              ? `<p class="text-xs text-ink-500 mt-1.5 line-clamp-2">${escapeHtml(item.excerpt)}</p>`
              : ""
          }

          <div class="mt-auto pt-4 flex flex-wrap items-center gap-1.5 border-t border-surface-100 mt-4">
            <a href="${viewUrl}" target="_blank" class="px-2.5 py-1.5 rounded-lg text-xs font-medium text-ink-700 bg-surface-100 hover:bg-surface-200 transition">
              Перегляд ↗
            </a>
            <button type="button" data-edit="${escapeHtml(item.id)}" class="px-2.5 py-1.5 rounded-lg text-xs font-medium text-brand-700 bg-brand-50 hover:bg-brand-100 transition">
              Редагувати
            </button>
            <button type="button" data-toggle="${escapeHtml(item.id)}" class="px-2.5 py-1.5 rounded-lg text-xs font-medium text-ink-600 hover:bg-surface-100 transition">
              ${isDraft ? "Опублікувати" : "В чернетку"}
            </button>
            <button type="button" data-delete="${escapeHtml(item.id)}" class="ml-auto px-2.5 py-1.5 rounded-lg text-xs font-medium text-red-600 hover:bg-red-50 transition">
              Видалити
            </button>
          </div>
        </div>
      `;

      listEl.appendChild(card);
    });
  }

  $("search-news").addEventListener("input", (e) => {
    state.search = e.target.value;
    renderNewsGrid();
  });

  document.querySelectorAll(".filter-btn").forEach((btn) => {
    btn.addEventListener("click", () => {
      state.filter = btn.dataset.filter;
      document.querySelectorAll(".filter-btn").forEach((b) => {
        const active = b.dataset.filter === state.filter;
        b.classList.toggle("bg-ink-900", active);
        b.classList.toggle("text-white", active);
        b.classList.toggle("text-ink-500", !active);
      });
      renderNewsGrid();
    });
  });

  $("news-list").addEventListener("click", async (e) => {
    const editBtn = e.target.closest("[data-edit]");
    if (editBtn) {
      const item = state.items.find((x) => x.id === editBtn.dataset.edit);
      if (item) openEditorModal(item);
      return;
    }

    const toggleBtn = e.target.closest("[data-toggle]");
    if (toggleBtn) {
      const id = toggleBtn.dataset.toggle;
      toggleBtn.disabled = true;
      const res = await apiFetch("toggle_status", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ id }),
      });
      if (res.ok) {
        const st = res.data.item && res.data.item.status === "draft" ? "переведено в чернетку" : "опубліковано";
        showToast("Новину " + st + ".");
        await loadNewsList();
      } else {
        showToast(res.data.error || "Помилка зміни статусу.", "error");
        toggleBtn.disabled = false;
      }
      return;
    }

    const delBtn = e.target.closest("[data-delete]");
    if (delBtn) {
      const item = state.items.find((x) => x.id === delBtn.dataset.delete);
      if (item) openDeleteModal(item);
    }
  });

  // ==================== ПЕРЕМИКАЧ РЕЖИМІВ РЕДАКТОРА ====================

  function syncBlocksFromDom() {
    document.querySelectorAll("[data-block-uid]").forEach((card) => {
      const uid = card.dataset.blockUid;
      const block = state.blocks.find((b) => b.uid === uid);
      if (!block) return;

      if (block.type === "text") {
        const ed = card.querySelector(".block-rich-editor");
        if (ed) block.html = ed.innerHTML;
      } else if (block.type === "image" || block.type === "gallery") {
        const cap = card.querySelector(".block-caption-input");
        if (cap) block.caption = cap.value;
      }
    });
  }

  function applyEditorModeUI() {
    const isArticle = state.editorMode === "article";
    $("mode-photos-panel").classList.toggle("hidden", isArticle);
    $("mode-article-panel").classList.toggle("hidden", !isArticle);

    document.querySelectorAll(".mode-btn").forEach((btn) => {
      const active = btn.dataset.mode === state.editorMode;
      btn.classList.toggle("bg-white", active);
      btn.classList.toggle("text-ink-900", active);
      btn.classList.toggle("shadow-sm", active);
      btn.classList.toggle("text-ink-500", !active);
    });

    if (!$("edit-id").value) {
      $("modal-subtitle").textContent = isArticle
        ? "Зберіть статтю з блоків: текст, фото з підписами та галереї в будь-якому порядку"
        : "Завантажте 1 або кілька картинок — новина опублікується за 15 секунд";
    }
  }

  function switchEditorMode(targetMode) {
    if (targetMode === state.editorMode) return;
    syncBlocksFromDom();

    if (targetMode === "article") {
      // Переносимо вже додані фото у конструктор, якщо блоків ще немає
      if (state.blocks.length === 0) {
        state.blocks.push({ uid: nextUid(), type: "text", html: "" });
        if (state.editorPhotos.length === 1) {
          state.blocks.push({ uid: nextUid(), type: "image", photo: state.editorPhotos[0], caption: "" });
        } else if (state.editorPhotos.length > 1) {
          state.blocks.push({ uid: nextUid(), type: "gallery", photos: state.editorPhotos.slice(), caption: "" });
        }
      }
      state.editorMode = "article";
      applyEditorModeUI();
      renderBlocks();
      renderCoverPreview();
    } else {
      // Переносимо фото з блоків у швидкий режим, якщо там порожньо
      if (state.editorPhotos.length === 0) {
        const collected = [];
        state.blocks.forEach((b) => {
          if (b.type === "image" && b.photo) collected.push(b.photo);
          if (b.type === "gallery" && Array.isArray(b.photos)) {
            b.photos.forEach((p) => collected.push(p));
          }
        });
        if (collected.length > 0) state.editorPhotos = collected;
      }
      state.editorMode = "photos";
      applyEditorModeUI();
      renderEditorPhotos();
    }
  }

  document.querySelectorAll(".mode-btn").forEach((btn) => {
    btn.addEventListener("click", () => switchEditorMode(btn.dataset.mode));
  });

  // ==================== ВІДКРИТТЯ / ЗАКРИТТЯ МОДАЛКИ ====================

  function cleanupAllObjectUrls() {
    const seen = new Set();
    const safeRevoke = (p) => {
      if (p && p.kind === "new" && p.previewUrl && !seen.has(p.previewUrl)) {
        seen.add(p.previewUrl);
        revokePhotoObj(p);
      }
    };
    state.editorPhotos.forEach(safeRevoke);
    if (state.customCover) safeRevoke(state.customCover);
    state.blocks.forEach((b) => {
      if (b.type === "image" && b.photo) safeRevoke(b.photo);
      if (b.type === "gallery" && Array.isArray(b.photos)) b.photos.forEach(safeRevoke);
    });
  }

  function openEditorModal(item = null) {
    cleanupAllObjectUrls();
    state.editorPhotos = [];
    state.blocks = [];
    state.customCover = null;
    $("form-error").classList.add("hidden");
    $("file-input").value = "";
    $("cover-file-input").value = "";

    const isEdit = Boolean(item);
    $("edit-id").value = isEdit ? item.id : "";
    $("modal-title").textContent = isEdit ? "Редагувати новину" : "Нова новина";
    setNewsDateIso(isEdit && item.date ? item.date : state.today);
    $("news-folder").value = "";
    $("folder-name-wrap").classList.toggle("hidden", isEdit);
    $("news-status").value = isEdit && item.status === "draft" ? "draft" : "published";
    $("news-title").value = isEdit ? (item.title || "") : "";
    $("news-excerpt").value = isEdit ? (item.excerpt || "") : "";

    if (isEdit) {
      $("modal-subtitle").textContent = `Папка на сервері: /image/news/${item.slug}/`;
      const hasBlocks = Array.isArray(item.blocks) && item.blocks.length > 0;
      const isLegacyArticle =
        item.mode === "article" ||
        hasBlocks ||
        Boolean((item.title || "").trim() || (item.content_html || "").trim());

      if (isLegacyArticle) {
        state.editorMode = "article";
        if (hasBlocks) {
          state.blocks = item.blocks.map((b) => {
            if (b.type === "text") {
              return { uid: nextUid(), type: "text", html: b.html || "" };
            }
            if (b.type === "image") {
              return {
                uid: nextUid(),
                type: "image",
                photo: b.url ? makeExistingPhotoObj(b) : null,
                caption: b.caption || "",
              };
            }
            if (b.type === "gallery") {
              return {
                uid: nextUid(),
                type: "gallery",
                photos: Array.isArray(b.images) ? b.images.map(makeExistingPhotoObj) : [],
                caption: b.caption || "",
              };
            }
            return null;
          }).filter(Boolean);
        } else {
          // М'яка конвертація новин, створених у попередній версії (текст + фото внизу) у блоки!
          if ((item.content_html || "").trim()) {
            state.blocks.push({ uid: nextUid(), type: "text", html: item.content_html });
          } else {
            state.blocks.push({ uid: nextUid(), type: "text", html: "" });
          }
          const imgs = Array.isArray(item.images) ? item.images : [];
          if (imgs.length === 1) {
            state.blocks.push({ uid: nextUid(), type: "image", photo: makeExistingPhotoObj(imgs[0]), caption: "" });
          } else if (imgs.length > 1) {
            imgs.forEach((im) => {
              state.blocks.push({ uid: nextUid(), type: "image", photo: makeExistingPhotoObj(im), caption: "" });
            });
          }
        }

        // Якщо обкладинка відрізняється від першого фото в блоках — показати її як окрему обкладинку
        const firstBlockPhoto = getFirstArticlePhoto();
        if (item.cover && item.cover.url && (!firstBlockPhoto || firstBlockPhoto.url !== item.cover.url)) {
          state.customCover = makeExistingPhotoObj(item.cover);
        }
      } else {
        state.editorMode = "photos";
        state.editorPhotos = Array.isArray(item.images) ? item.images.map(makeExistingPhotoObj) : [];
      }
    } else {
      state.editorMode = "photos";
    }

    applyEditorModeUI();
    updateSubmitButtonLabel();
    renderEditorPhotos();
    renderBlocks();
    renderCoverPreview();
    if (!isEdit) updateSlugPreview();

    $("editor-modal").classList.remove("hidden");
    document.body.style.overflow = "hidden";
  }

  function closeEditorModal() {
    $("editor-modal").classList.add("hidden");
    document.body.style.overflow = "";
    cleanupAllObjectUrls();
    state.editorPhotos = [];
    state.blocks = [];
    state.customCover = null;
  }

  function updateSubmitButtonLabel() {
    const isEdit = $("edit-id").value !== "";
    const isDraft = $("news-status").value === "draft";
    if (isEdit) {
      $("btn-submit-text").textContent = "Зберегти зміни";
    } else {
      $("btn-submit-text").textContent = isDraft ? "Зберегти чернетку" : "Опублікувати новину";
    }
  }

  $("news-status").addEventListener("change", updateSubmitButtonLabel);
  $("btn-new-news").addEventListener("click", () => openEditorModal(null));
  $("btn-empty-add").addEventListener("click", () => openEditorModal(null));
  $("modal-close").addEventListener("click", closeEditorModal);
  $("btn-cancel-form").addEventListener("click", closeEditorModal);

  function updateSlugPreview() {
    clearTimeout(state.slugTimer);
    state.slugTimer = setTimeout(async () => {
      const date = $("news-date").value || state.today;
      const name = $("news-folder").value.trim() || $("news-title").value.trim();
      const res = await fetch(
        `./api.php?action=preview_slug&date=${encodeURIComponent(date)}&name=${encodeURIComponent(name)}`
      );
      if (res.ok) {
        const data = await res.json();
        if (data.slug) {
          $("slug-preview").textContent = `Папка: /image/news/${data.slug}/`;
        }
      }
    }, 220);
  }

  $("news-date").addEventListener("change", () => {
    if ($("news-date").value) {
      $("news-date-display").value = isoToDisplayDate($("news-date").value);
      $("news-date-display").classList.remove("border-red-400");
    }
    updateSlugPreview();
  });

  $("btn-news-date-picker").addEventListener("click", () => {
    const isoInput = $("news-date");
    const parsed = parseDisplayDateToIso($("news-date-display").value);
    if (parsed) isoInput.value = parsed;
    if (typeof isoInput.showPicker === "function") {
      try {
        isoInput.showPicker();
        return;
      } catch (_) {}
    }
    isoInput.focus();
    isoInput.click();
  });

  $("news-date-display").addEventListener("input", (e) => {
    const el = e.target;
    const isDeleting = e.inputType && e.inputType.startsWith("delete");
    let val = el.value.replace(/[^\d.\-\/]/g, "");

    if (/^\d{8}$/.test(val)) {
      val = `${val.slice(0, 2)}.${val.slice(2, 4)}.${val.slice(4, 8)}`;
    } else if (!isDeleting) {
      if (/^\d{2}$/.test(val)) val += ".";
      else if (/^\d{2}\.\d{2}$/.test(val)) val += ".";
    }

    if (el.value !== val) el.value = val;

    const parsed = parseDisplayDateToIso(val);
    if (parsed) {
      $("news-date").value = parsed;
      el.classList.remove("border-red-400");
      updateSlugPreview();
    }
  });

  $("news-date-display").addEventListener("blur", (e) => {
    const el = e.target;
    const parsed = parseDisplayDateToIso(el.value);
    if (parsed) {
      $("news-date").value = parsed;
      el.value = isoToDisplayDate(parsed);
      el.classList.remove("border-red-400");
    } else if (el.value.trim() !== "") {
      el.classList.add("border-red-400");
    }
  });
  $("news-folder").addEventListener("input", updateSlugPreview);
  $("news-title").addEventListener("input", () => {
    if (!$("edit-id").value && !$("news-folder").value.trim()) {
      updateSlugPreview();
    }
  });

  // ==================== РЕЖИМ 1: ШВИДКІ ФОТО ====================

  function addFilesToQuickPhotos(fileList) {
    const files = Array.from(fileList || []);
    let rejected = 0;

    files.forEach((file) => {
      if (state.editorPhotos.length >= 20) return;
      if (!isValidImageFile(file)) {
        rejected++;
        return;
      }
      state.editorPhotos.push(makeNewPhotoObj(file));
    });

    if (rejected > 0) {
      showToast("Деякі файли пропущено — дозволені лише JPG, PNG, WebP.", "error");
    }
    renderEditorPhotos();
  }

  const dropzone = $("dropzone");
  const fileInput = $("file-input");

  dropzone.addEventListener("click", () => fileInput.click());
  fileInput.addEventListener("change", (e) => {
    addFilesToQuickPhotos(e.target.files);
    fileInput.value = "";
  });

  ["dragenter", "dragover"].forEach((ev) => {
    dropzone.addEventListener(ev, (e) => {
      e.preventDefault();
      e.stopPropagation();
      dropzone.classList.add("dropzone-active");
    });
  });

  ["dragleave", "drop"].forEach((ev) => {
    dropzone.addEventListener(ev, (e) => {
      e.preventDefault();
      e.stopPropagation();
      dropzone.classList.remove("dropzone-active");
    });
  });

  dropzone.addEventListener("drop", (e) => {
    if (e.dataTransfer && e.dataTransfer.files) {
      addFilesToQuickPhotos(e.dataTransfer.files);
    }
  });

  function movePhoto(fromIdx, toIdx) {
    if (toIdx < 0 || toIdx >= state.editorPhotos.length || fromIdx === toIdx) return;
    const [moved] = state.editorPhotos.splice(fromIdx, 1);
    state.editorPhotos.splice(toIdx, 0, moved);
    renderEditorPhotos();
  }

  function renderEditorPhotos() {
    const grid = $("photos-grid");
    grid.innerHTML = "";
    grid.classList.toggle("hidden", state.editorPhotos.length === 0);

    state.editorPhotos.forEach((photo, idx) => {
      const src = photoSrc(photo);
      const isCover = idx === 0;

      const card = document.createElement("div");
      card.className = "photo-card relative rounded-xl border border-surface-200 bg-surface-50 overflow-hidden group cursor-move";
      card.draggable = true;
      card.dataset.index = String(idx);

      card.innerHTML = `
        <div class="aspect-[4/3] bg-surface-200 overflow-hidden">
          <img src="${escapeHtml(src)}" alt="" class="w-full h-full object-cover pointer-events-none" />
        </div>
        ${
          isCover
            ? `<span class="absolute top-1.5 left-1.5 px-2 py-0.5 rounded-md bg-brand-600 text-white text-[10px] font-semibold shadow-sm">Обкладинка</span>`
            : `<span class="absolute top-1.5 left-1.5 px-1.5 py-0.5 rounded-md bg-black/60 text-white text-[10px]">#${idx + 1}</span>`
        }
        <button type="button" data-photo-remove="${idx}" title="Прибрати фото" class="absolute top-1.5 right-1.5 w-6 h-6 rounded-full bg-black/70 text-white text-xs flex items-center justify-center hover:bg-red-600 transition">✕</button>
        <div class="px-2 py-1.5 bg-white flex items-center justify-between gap-1 text-[11px] text-ink-500">
          <span class="truncate">${photo.kind === "new" ? formatBytes(photo.size) : "На сервері"}</span>
          <div class="flex items-center gap-0.5 shrink-0">
            ${!isCover ? `<button type="button" data-photo-cover="${idx}" title="Зробити обкладинкою" class="px-1 py-0.5 rounded hover:bg-brand-50 text-amber-500 font-bold">★</button>` : ""}
            <button type="button" data-photo-left="${idx}" title="Ліворуч" class="px-1 py-0.5 rounded hover:bg-surface-100 ${idx === 0 ? "opacity-30 pointer-events-none" : ""}">◀</button>
            <button type="button" data-photo-right="${idx}" title="Праворуч" class="px-1 py-0.5 rounded hover:bg-surface-100 ${idx === state.editorPhotos.length - 1 ? "opacity-30 pointer-events-none" : ""}">▶</button>
          </div>
        </div>
      `;

      card.addEventListener("dragstart", () => {
        state.dragIndex = idx;
        card.classList.add("dragging");
      });
      card.addEventListener("dragend", () => {
        card.classList.remove("dragging");
        document.querySelectorAll(".photo-card").forEach((c) => c.classList.remove("drag-over"));
      });
      card.addEventListener("dragover", (e) => {
        e.preventDefault();
        card.classList.add("drag-over");
      });
      card.addEventListener("dragleave", () => card.classList.remove("drag-over"));
      card.addEventListener("drop", (e) => {
        e.preventDefault();
        card.classList.remove("drag-over");
        if (state.dragIndex !== null && state.dragIndex !== idx) {
          movePhoto(state.dragIndex, idx);
        }
        state.dragIndex = null;
      });

      grid.appendChild(card);
    });
  }

  $("photos-grid").addEventListener("click", (e) => {
    const rm = e.target.closest("[data-photo-remove]");
    if (rm) {
      const idx = parseInt(rm.dataset.photoRemove, 10);
      const removed = state.editorPhotos.splice(idx, 1)[0];
      revokePhotoObj(removed);
      renderEditorPhotos();
      return;
    }
    const cov = e.target.closest("[data-photo-cover]");
    if (cov) {
      movePhoto(parseInt(cov.dataset.photoCover, 10), 0);
      return;
    }
    const left = e.target.closest("[data-photo-left]");
    if (left) {
      const i = parseInt(left.dataset.photoLeft, 10);
      movePhoto(i, i - 1);
      return;
    }
    const right = e.target.closest("[data-photo-right]");
    if (right) {
      const i = parseInt(right.dataset.photoRight, 10);
      movePhoto(i, i + 1);
    }
  });

  // ==================== РЕЖИМ 2: ОБКЛАДИНКА І КОНСТРУКТОР БЛОКІВ ====================

  function getFirstArticlePhoto() {
    for (const b of state.blocks) {
      if (b.type === "image" && b.photo) return b.photo;
      if (b.type === "gallery" && Array.isArray(b.photos) && b.photos.length > 0) return b.photos[0];
    }
    return null;
  }

  function renderCoverPreview() {
    const box = $("cover-preview-box");
    const statusText = $("cover-status-text");
    const resetBtn = $("btn-reset-cover");

    const activeCover = state.customCover || getFirstArticlePhoto();
    if (activeCover) {
      box.innerHTML = `<img src="${escapeHtml(photoSrc(activeCover))}" alt="" class="w-full h-full object-cover" />`;
    } else {
      box.innerHTML = `<span class="text-[11px] text-ink-400">Немає</span>`;
    }

    if (state.customCover) {
      statusText.textContent = "Обрано окрему обкладинку: " + (state.customCover.name || "фото");
      resetBtn.classList.remove("hidden");
    } else if (activeCover) {
      statusText.textContent = "Автоматично — перше фото зі статті";
      resetBtn.classList.add("hidden");
    } else {
      statusText.textContent = "Додайте фото в будь-який блок або оберіть обкладинку";
      resetBtn.classList.add("hidden");
    }
  }

  $("btn-pick-cover").addEventListener("click", () => $("cover-file-input").click());
  $("cover-file-input").addEventListener("change", (e) => {
    const file = e.target.files && e.target.files[0];
    if (!file) return;
    if (!isValidImageFile(file)) {
      showToast("Дозволені лише JPG, PNG, WebP.", "error");
      return;
    }
    if (state.customCover) revokePhotoObj(state.customCover);
    state.customCover = makeNewPhotoObj(file);
    $("cover-file-input").value = "";
    renderCoverPreview();
  });

  $("btn-reset-cover").addEventListener("click", () => {
    if (state.customCover) revokePhotoObj(state.customCover);
    state.customCover = null;
    renderCoverPreview();
  });

  function addBlock(type) {
    syncBlocksFromDom();
    let newBlock;
    if (type === "text") {
      newBlock = { uid: nextUid(), type: "text", html: "" };
    } else if (type === "image") {
      newBlock = { uid: nextUid(), type: "image", photo: null, caption: "" };
    } else {
      newBlock = { uid: nextUid(), type: "gallery", photos: [], caption: "" };
    }
    state.blocks.push(newBlock);
    renderBlocks();

    // Фокус на щойно створений блок
    const card = document.querySelector(`[data-block-uid="${newBlock.uid}"]`);
    if (card) {
      card.scrollIntoView({ behavior: "smooth", block: "nearest" });
      const ed = card.querySelector(".block-rich-editor");
      if (ed) ed.focus();
    }
  }

  document.querySelectorAll("[data-add-block]").forEach((btn) => {
    btn.addEventListener("click", () => addBlock(btn.dataset.addBlock));
  });

  function renderBlocks() {
    const container = $("blocks-container");
    container.innerHTML = "";

    if (state.blocks.length === 0) {
      container.innerHTML = `
        <div class="rounded-xl border border-dashed border-surface-200 p-6 text-center text-xs text-ink-400">
          Поки що немає жодного блоку. Натисніть <strong>+ Текст</strong>, <strong>+ Фото</strong> або <strong>+ Галерея</strong> нижче.
        </div>
      `;
      renderCoverPreview();
      return;
    }

    const typeLabels = {
      text: { label: "Текст", cls: "bg-blue-50 text-blue-700 border-blue-200" },
      image: { label: "Фото", cls: "bg-brand-50 text-brand-700 border-brand-200" },
      gallery: { label: "Галерея", cls: "bg-purple-50 text-purple-700 border-purple-200" },
    };

    state.blocks.forEach((block, idx) => {
      const meta = typeLabels[block.type] || typeLabels.text;
      const card = document.createElement("div");
      card.className = "rounded-2xl border border-surface-200 bg-white overflow-hidden shadow-sm";
      card.dataset.blockUid = block.uid;

      const headerHtml = `
        <div class="flex items-center justify-between px-3.5 py-2 bg-surface-50 border-b border-surface-200">
          <div class="flex items-center gap-2">
            <span class="text-[11px] font-semibold text-ink-400">#${idx + 1}</span>
            <span class="px-2 py-0.5 rounded-md border text-[11px] font-semibold ${meta.cls}">${meta.label}</span>
          </div>
          <div class="flex items-center gap-1">
            <button type="button" data-blk-up="${idx}" title="Перемістити вище" class="px-2 py-1 rounded-lg text-xs text-ink-600 hover:bg-surface-200 ${idx === 0 ? "opacity-30 pointer-events-none" : ""}">↑</button>
            <button type="button" data-blk-down="${idx}" title="Перемістити нижче" class="px-2 py-1 rounded-lg text-xs text-ink-600 hover:bg-surface-200 ${idx === state.blocks.length - 1 ? "opacity-30 pointer-events-none" : ""}">↓</button>
            <button type="button" data-blk-del="${idx}" title="Видалити блок" class="px-2 py-1 rounded-lg text-xs text-red-600 hover:bg-red-50">✕</button>
          </div>
        </div>
      `;

      let bodyHtml = "";

      if (block.type === "text") {
        bodyHtml = `
          <div>
            <div class="rt-toolbar flex flex-wrap items-center gap-1 px-2.5 py-1.5 bg-white border-b border-surface-100">
              <button type="button" data-rt-normal="1" class="rt-toolbar-btn" title="Звичайний текст (абзац)">Текст</button>
              <button type="button" data-rt-heading="H2" class="rt-toolbar-btn font-semibold" title="Підзаголовок (повторний клік повертає звичайний текст)">H2</button>
              <span class="w-px h-4 bg-surface-200 mx-0.5"></span>
              <button type="button" data-rt-cmd="bold" class="rt-toolbar-btn font-bold" title="Жирний">B</button>
              <button type="button" data-rt-cmd="italic" class="rt-toolbar-btn italic" title="Курсив">I</button>
              <button type="button" data-rt-cmd="underline" class="rt-toolbar-btn underline" title="Підкреслений">U</button>
              <span class="w-px h-4 bg-surface-200 mx-0.5"></span>
              <button type="button" data-rt-list="insertUnorderedList" class="rt-toolbar-btn" title="Маркований список">• Список</button>
              <button type="button" data-rt-list="insertOrderedList" class="rt-toolbar-btn" title="Нумерований список">1. Список</button>
              <button type="button" data-rt-link="1" class="rt-toolbar-btn" title="Додати або змінити посилання">Посилання</button>
              <button type="button" data-rt-clear="1" class="rt-toolbar-btn ml-auto text-ink-400 hover:text-ink-900" title="Скинути все форматування до звичайного тексту">Очистити</button>
            </div>
            <div
              class="block-rich-editor rich-editor px-4 py-3 text-sm text-ink-900 bg-white"
              contenteditable="true"
              data-placeholder="Напишіть абзац тексту... (текст із Word очиститься автоматично)"
            ></div>
          </div>
        `;
      } else if (block.type === "image") {
        if (block.photo) {
          bodyHtml = `
            <div class="p-3.5 space-y-3">
              <div class="flex flex-col sm:flex-row gap-3.5 items-start">
                <div class="w-full sm:w-52 aspect-[16/10] rounded-xl bg-surface-100 overflow-hidden border border-surface-200 shrink-0">
                  <img src="${escapeHtml(photoSrc(block.photo))}" alt="" class="w-full h-full object-cover" />
                </div>
                <div class="flex-1 w-full space-y-2.5">
                  <div>
                    <label class="block text-[11px] font-medium text-ink-500 mb-1">Підпис під фото (необов'язково)</label>
                    <input
                      type="text"
                      value="${escapeHtml(block.caption || "")}"
                      placeholder="Наприклад: Виступ директора коледжу на відкритті заходу"
                      class="block-caption-input w-full rounded-xl border border-gray-300 px-3 py-2 text-xs text-ink-900 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20"
                    />
                  </div>
                  <div class="flex items-center gap-2">
                    <input type="file" accept="image/jpeg,image/png,image/webp,image/gif" class="block-single-file hidden" />
                    <button type="button" data-blk-pick-img="${idx}" class="px-3 py-1.5 rounded-lg border border-surface-200 bg-surface-50 text-xs font-medium text-ink-700 hover:bg-surface-200/70 transition">
                      Замінити фото
                    </button>
                    <span class="text-[11px] text-ink-400 truncate">${escapeHtml(block.photo.name || "")}</span>
                  </div>
                </div>
              </div>
            </div>
          `;
        } else {
          bodyHtml = `
            <div class="p-3.5 space-y-2.5">
              <input type="file" accept="image/jpeg,image/png,image/webp,image/gif" class="block-single-file hidden" />
              <div data-blk-drop-single="${idx}" data-blk-pick-img="${idx}" class="rounded-xl border-2 border-dashed border-gray-300 bg-surface-50 p-5 text-center cursor-pointer hover:border-brand-600 hover:bg-brand-50/40 transition">
                <p class="text-xs font-medium text-ink-900">Перетягніть фото сюди або <span class="text-brand-600 underline">оберіть файл</span></p>
                <p class="text-[11px] text-ink-400 mt-0.5">JPG, PNG, WebP · автоматично оптимізується</p>
              </div>
              <input
                type="text"
                value="${escapeHtml(block.caption || "")}"
                placeholder="Підпис під фото (необов'язково)"
                class="block-caption-input w-full rounded-xl border border-gray-300 px-3 py-2 text-xs text-ink-900 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20"
              />
            </div>
          `;
        }
      } else if (block.type === "gallery") {
        const gPhotos = Array.isArray(block.photos) ? block.photos : [];
        const thumbsHtml = gPhotos
          .map(
            (p, gi) => `
            <div class="relative rounded-xl border border-surface-200 overflow-hidden bg-surface-50">
              <div class="aspect-[4/3] bg-surface-200 overflow-hidden">
                <img src="${escapeHtml(photoSrc(p))}" alt="" class="w-full h-full object-cover" />
              </div>
              <button type="button" data-gal-rm="${idx}:${gi}" class="absolute top-1 right-1 w-5 h-5 rounded-full bg-black/70 text-white text-[10px] flex items-center justify-center hover:bg-red-600">✕</button>
              <div class="px-1.5 py-1 bg-white flex items-center justify-between text-[10px] text-ink-500">
                <span>#${gi + 1}</span>
                <div class="flex gap-0.5">
                  <button type="button" data-gal-left="${idx}:${gi}" class="px-1 rounded hover:bg-surface-100 ${gi === 0 ? "opacity-30 pointer-events-none" : ""}">◀</button>
                  <button type="button" data-gal-right="${idx}:${gi}" class="px-1 rounded hover:bg-surface-100 ${gi === gPhotos.length - 1 ? "opacity-30 pointer-events-none" : ""}">▶</button>
                </div>
              </div>
            </div>
          `
          )
          .join("");

        bodyHtml = `
          <div class="p-3.5 space-y-3">
            <input type="file" accept="image/jpeg,image/png,image/webp,image/gif" multiple class="block-gallery-files hidden" />
            <div data-blk-drop-gallery="${idx}" data-blk-pick-gallery="${idx}" class="rounded-xl border-2 border-dashed border-gray-300 bg-surface-50 p-4 text-center cursor-pointer hover:border-brand-600 hover:bg-brand-50/40 transition">
              <p class="text-xs font-medium text-ink-900">Перетягніть кілька фото або <span class="text-brand-600 underline">додайте у галерею</span></p>
              <p class="text-[11px] text-ink-400 mt-0.5">Фото відобразяться охайною сіткою поруч</p>
            </div>
            ${gPhotos.length > 0 ? `<div class="grid grid-cols-3 sm:grid-cols-4 gap-2">${thumbsHtml}</div>` : ""}
            <input
              type="text"
              value="${escapeHtml(block.caption || "")}"
              placeholder="Загальний підпис під галереєю (необов'язково)"
              class="block-caption-input w-full rounded-xl border border-gray-300 px-3 py-2 text-xs text-ink-900 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-600/20"
            />
          </div>
        `;
      }

      card.innerHTML = headerHtml + bodyHtml;

      // Підставляємо збережений HTML для текстового блоку + чисту вставку + Enter після H2 (модуль rich-editor.js)
      if (block.type === "text" && window.VspRichEditor) {
        window.VspRichEditor.attachEditor(card, card.querySelector(".block-rich-editor"), block.html || "");
      }

      // Drag-and-drop на блок фото або галереї
      const singleDrop = card.querySelector("[data-blk-drop-single]");
      if (singleDrop) {
        ["dragenter", "dragover"].forEach((ev) =>
          singleDrop.addEventListener(ev, (e) => {
            e.preventDefault();
            singleDrop.classList.add("dropzone-active");
          })
        );
        ["dragleave", "drop"].forEach((ev) =>
          singleDrop.addEventListener(ev, (e) => {
            e.preventDefault();
            singleDrop.classList.remove("dropzone-active");
          })
        );
        singleDrop.addEventListener("drop", (e) => {
          const f = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
          if (f && isValidImageFile(f)) {
            syncBlocksFromDom();
            if (block.photo) revokePhotoObj(block.photo);
            block.photo = makeNewPhotoObj(f);
            renderBlocks();
          } else if (f) {
            showToast("Дозволені лише JPG, PNG, WebP.", "error");
          }
        });
      }

      const galDrop = card.querySelector("[data-blk-drop-gallery]");
      if (galDrop) {
        ["dragenter", "dragover"].forEach((ev) =>
          galDrop.addEventListener(ev, (e) => {
            e.preventDefault();
            galDrop.classList.add("dropzone-active");
          })
        );
        ["dragleave", "drop"].forEach((ev) =>
          galDrop.addEventListener(ev, (e) => {
            e.preventDefault();
            galDrop.classList.remove("dropzone-active");
          })
        );
        galDrop.addEventListener("drop", (e) => {
          const files = Array.from((e.dataTransfer && e.dataTransfer.files) || []);
          if (files.length > 0) {
            syncBlocksFromDom();
            files.forEach((f) => {
              if (isValidImageFile(f)) block.photos.push(makeNewPhotoObj(f));
            });
            renderBlocks();
          }
        });
      }

      // Обробка вибору файлів через input
      const singleInput = card.querySelector(".block-single-file");
      if (singleInput) {
        singleInput.addEventListener("change", (e) => {
          const f = e.target.files && e.target.files[0];
          if (!f) return;
          if (!isValidImageFile(f)) {
            showToast("Дозволені лише JPG, PNG, WebP.", "error");
            return;
          }
          syncBlocksFromDom();
          if (block.photo) revokePhotoObj(block.photo);
          block.photo = makeNewPhotoObj(f);
          renderBlocks();
        });
      }

      const galInput = card.querySelector(".block-gallery-files");
      if (galInput) {
        galInput.addEventListener("change", (e) => {
          const files = Array.from(e.target.files || []);
          if (files.length === 0) return;
          syncBlocksFromDom();
          let bad = 0;
          files.forEach((f) => {
            if (isValidImageFile(f)) block.photos.push(makeNewPhotoObj(f));
            else bad++;
          });
          if (bad > 0) showToast("Деякі файли пропущено — дозволені лише JPG, PNG, WebP.", "error");
          renderBlocks();
        });
      }

      container.appendChild(card);
    });

    renderCoverPreview();
  }

  // ==================== ТЕКСТОВИЙ РЕДАКТОР (ПІДКЛЮЧЕННЯ МОДУЛЯ) ====================

  if (window.VspRichEditor) {
    window.VspRichEditor.bindContainer($("blocks-container"), {
      isOpen: () => !$("editor-modal").classList.contains("hidden"),
    });
  }

  // Делеговані кліки всередині конструктора блоків
  $("blocks-container").addEventListener("click", (e) => {
    const card = e.target.closest("[data-block-uid]");

    if (
      window.VspRichEditor &&
      window.VspRichEditor.handleToolbarClick(e, card, {
        onError: (msg) => showToast(msg, "error"),
      })
    ) {
      return;
    }

    // Вибір фото для блоку image
    const pickImg = e.target.closest("[data-blk-pick-img]");
    if (pickImg && card) {
      const inp = card.querySelector(".block-single-file");
      if (inp) inp.click();
      return;
    }

    // Вибір фото для блоку gallery
    const pickGal = e.target.closest("[data-blk-pick-gallery]");
    if (pickGal && card) {
      const inp = card.querySelector(".block-gallery-files");
      if (inp) inp.click();
      return;
    }

    // Сортування / видалення всередині галереї
    const galRm = e.target.closest("[data-gal-rm]");
    if (galRm) {
      syncBlocksFromDom();
      const [bi, gi] = galRm.dataset.galRm.split(":").map(Number);
      const removed = state.blocks[bi].photos.splice(gi, 1)[0];
      revokePhotoObj(removed);
      renderBlocks();
      return;
    }
    const galLeft = e.target.closest("[data-gal-left]");
    if (galLeft) {
      syncBlocksFromDom();
      const [bi, gi] = galLeft.dataset.galLeft.split(":").map(Number);
      if (gi > 0) {
        const arr = state.blocks[bi].photos;
        [arr[gi - 1], arr[gi]] = [arr[gi], arr[gi - 1]];
        renderBlocks();
      }
      return;
    }
    const galRight = e.target.closest("[data-gal-right]");
    if (galRight) {
      syncBlocksFromDom();
      const [bi, gi] = galRight.dataset.galRight.split(":").map(Number);
      const arr = state.blocks[bi].photos;
      if (gi < arr.length - 1) {
        [arr[gi], arr[gi + 1]] = [arr[gi + 1], arr[gi]];
        renderBlocks();
      }
      return;
    }

    // Переміщення та видалення блоку
    const up = e.target.closest("[data-blk-up]");
    if (up) {
      syncBlocksFromDom();
      const i = parseInt(up.dataset.blkUp, 10);
      if (i > 0) {
        [state.blocks[i - 1], state.blocks[i]] = [state.blocks[i], state.blocks[i - 1]];
        renderBlocks();
      }
      return;
    }
    const down = e.target.closest("[data-blk-down]");
    if (down) {
      syncBlocksFromDom();
      const i = parseInt(down.dataset.blkDown, 10);
      if (i < state.blocks.length - 1) {
        [state.blocks[i], state.blocks[i + 1]] = [state.blocks[i + 1], state.blocks[i]];
        renderBlocks();
      }
      return;
    }
    const del = e.target.closest("[data-blk-del]");
    if (del) {
      syncBlocksFromDom();
      const i = parseInt(del.dataset.blkDel, 10);
      const removed = state.blocks.splice(i, 1)[0];
      if (removed) {
        if (removed.type === "image" && removed.photo) revokePhotoObj(removed.photo);
        if (removed.type === "gallery" && Array.isArray(removed.photos)) removed.photos.forEach(revokePhotoObj);
      }
      renderBlocks();
    }
  });

  // ==================== ЗБЕРЕЖЕННЯ НОВИНИ ====================

  $("news-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const errBox = $("form-error");
    errBox.classList.add("hidden");

    const parsedDateIso = parseDisplayDateToIso($("news-date-display").value);
    if (!parsedDateIso) {
      errBox.textContent = "Вкажіть коректну дату у форматі ДД.ММ.РРРР (наприклад, 23.11.2026).";
      errBox.classList.remove("hidden");
      $("news-date-display").classList.add("border-red-400");
      $("news-date-display").focus();
      return;
    }
    $("news-date").value = parsedDateIso;

    const isEdit = $("edit-id").value !== "";
    const fd = new FormData();
    fd.append("csrf", state.csrf);
    fd.append("mode", state.editorMode);
    fd.append("date", parsedDateIso);
    fd.append("status", $("news-status").value);
    if (isEdit) {
      fd.append("id", $("edit-id").value);
    } else {
      fd.append("folder_name", $("news-folder").value.trim());
    }

    if (state.editorMode === "article") {
      syncBlocksFromDom();
      fd.append("title", $("news-title").value.trim());
      fd.append("excerpt", $("news-excerpt").value.trim());

      let fileSeq = 0;
      const attachPhotoRef = (photo) => {
        if (!photo) return "";
        if (photo.kind === "existing") return "existing:" + photo.url;
        const key = "u_" + fileSeq++;
        fd.append("block_files[]", photo.file, photo.name);
        fd.append("block_file_keys[]", key);
        return "file:" + key;
      };

      const manifest = [];
      let hasAnyContent = false;

      state.blocks.forEach((b) => {
        if (b.type === "text") {
          const html = (b.html || "").trim();
          const tmp = document.createElement("div");
          tmp.innerHTML = html;
          if ((tmp.textContent || "").trim() !== "") {
            manifest.push({ type: "text", html });
            hasAnyContent = true;
          }
        } else if (b.type === "image" && b.photo) {
          manifest.push({
            type: "image",
            ref: attachPhotoRef(b.photo),
            caption: (b.caption || "").trim(),
          });
          hasAnyContent = true;
        } else if (b.type === "gallery" && Array.isArray(b.photos) && b.photos.length > 0) {
          manifest.push({
            type: "gallery",
            caption: (b.caption || "").trim(),
            refs: b.photos.map(attachPhotoRef),
          });
          hasAnyContent = true;
        }
      });

      if (!hasAnyContent && !state.customCover) {
        errBox.textContent = "Додайте хоча б один заповнений блок із текстом або фото.";
        errBox.classList.remove("hidden");
        return;
      }

      fd.append("blocks_manifest", JSON.stringify(manifest));
      fd.append("cover_ref", state.customCover ? attachPhotoRef(state.customCover) : "");
    } else {
      if (state.editorPhotos.length === 0) {
        errBox.textContent = "Додайте хоча б одне фото для новини.";
        errBox.classList.remove("hidden");
        return;
      }

      fd.append("title", "");
      fd.append("excerpt", "");
      fd.append("content_html", "");

      if (isEdit) {
        const keepUrls = [];
        const orderTokens = [];
        let newCounter = 0;
        state.editorPhotos.forEach((p) => {
          if (p.kind === "existing") {
            keepUrls.push(p.url);
            orderTokens.push("existing:" + p.url);
          } else {
            fd.append("images[]", p.file, p.name);
            orderTokens.push("new:" + newCounter++);
          }
        });
        fd.append("keep_images", JSON.stringify(keepUrls));
        fd.append("image_order", JSON.stringify(orderTokens));
      } else {
        state.editorPhotos.forEach((p) => {
          if (p.kind === "new") fd.append("images[]", p.file, p.name);
        });
      }
    }

    const submitBtn = $("btn-submit-form");
    const submitText = $("btn-submit-text");
    submitBtn.disabled = true;
    submitText.textContent = "Обробка та збереження...";

    const res = await apiFetch(isEdit ? "update" : "create", {
      method: "POST",
      body: fd,
    });

    submitBtn.disabled = false;
    updateSubmitButtonLabel();

    if (!res.ok) {
      errBox.textContent = res.data.error || "Не вдалося зберегти новину.";
      errBox.classList.remove("hidden");
      return;
    }

    const savedUrl = res.data.url || null;
    closeEditorModal();
    await loadNewsList();
    showToast(isEdit ? "Зміни збережено!" : "Новину успішно додано!", "success", savedUrl, "Відкрити ↗");
  });

  // ==================== ВИДАЛЕННЯ НОВИНИ ====================

  function openDeleteModal(item) {
    state.deleteTargetId = item.id;
    const label = item.title && item.title.trim() ? `«${item.title.trim()}»` : `(${item.slug})`;
    $("delete-modal-text").textContent =
      `Ви впевнені, що хочете видалити новину ${label}? Її фото в папці /image/news/${item.slug}/ також будуть видалені.`;
    $("delete-modal").classList.remove("hidden");
  }

  function closeDeleteModal() {
    state.deleteTargetId = null;
    $("delete-modal").classList.add("hidden");
  }

  $("delete-cancel").addEventListener("click", closeDeleteModal);
  $("delete-confirm").addEventListener("click", async () => {
    if (!state.deleteTargetId) return;
    const btn = $("delete-confirm");
    btn.disabled = true;
    btn.textContent = "Видалення...";

    const res = await apiFetch("delete", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ id: state.deleteTargetId }),
    });

    btn.disabled = false;
    btn.textContent = "Так, видалити";
    closeDeleteModal();

    if (!res.ok) {
      showToast(res.data.error || "Помилка видалення.", "error");
      return;
    }

    showToast("Новину видалено.");
    await loadNewsList();
  });

  // ==================== ЗМІНА ПАРОЛЯ ====================

  $("password-form").addEventListener("submit", async (e) => {
    e.preventDefault();
    const form = e.target;
    const current_password = form.current_password.value;
    const new_username = form.new_username.value.trim();
    const new_password = form.new_password.value;
    const confirm_password = form.confirm_password.value;

    if (new_password !== confirm_password) {
      showToast("Новий пароль і підтвердження не збігаються.", "error");
      return;
    }

    const res = await apiFetch("change_password", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ current_password, new_username, new_password }),
    });

    if (!res.ok) {
      showToast(res.data.error || "Не вдалося оновити пароль.", "error");
      return;
    }

    form.reset();
    if (res.data.user) {
      state.user = res.data.user;
      $("sys-user").textContent = state.user;
    }
    showToast("Пароль успішно оновлено!");
  });

  // ==================== ГАРЯЧІ КЛАВІШІ ТА СТАРТ ====================

  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") {
      if (!$("delete-modal").classList.contains("hidden")) {
        closeDeleteModal();
      } else if (!$("editor-modal").classList.contains("hidden")) {
        closeEditorModal();
      }
    }
  });

  if (state.authenticated) {
    loadNewsList();
  }
})();
