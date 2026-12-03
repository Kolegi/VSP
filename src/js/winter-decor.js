(function () {
  "use strict";

  if (window.__vspWinterLoaded) return;
  window.__vspWinterLoaded = true;

  const WINTER_CONFIG = {
    enabled: true,
    // Автоматично працює з 1 грудня по 20 січня
    autoDate: true,
    startMonth: 12,
    startDay: 1,
    endMonth: 1,
    endDay: 20,
    desktopFlakes: 30,
    mobileFlakes: 14,
    maxDriftDesktop: 24,
    maxDriftMobile: 16,
  };

  const STORAGE_KEY = "vsp_winter_decor";

  function isWithinSeason(now) {
    if (!WINTER_CONFIG.autoDate) return true;
    const month = now.getMonth() + 1;
    const day = now.getDate();

    const startVal = WINTER_CONFIG.startMonth * 100 + WINTER_CONFIG.startDay;
    const endVal = WINTER_CONFIG.endMonth * 100 + WINTER_CONFIG.endDay;
    const currVal = month * 100 + day;

    if (startVal <= endVal) {
      return currVal >= startVal && currVal <= endVal;
    }
    return currVal >= startVal || currVal <= endVal;
  }

  if (!WINTER_CONFIG.enabled || !isWithinSeason(new Date())) {
    return;
  }

  const prefersReduced =
    window.matchMedia &&
    window.matchMedia("(prefers-reduced-motion: reduce)").matches;

  let savedPref = null;
  try {
    savedPref = localStorage.getItem(STORAGE_KEY);
  } catch (_) {}

  let isActive = savedPref !== null ? savedPref === "on" : !prefersReduced;
  document.documentElement.classList.toggle("vsp-winter-off", !isActive);

  function createRng(seed) {
    let s = seed >>> 0;
    return function () {
      s = (s * 1664525 + 1013904223) >>> 0;
      return s / 4294967296;
    };
  }

  function cubicAt(p0, p1, p2, p3, t) {
    const u = 1 - t;
    return (
      u * u * u * p0 +
      3 * u * u * t * p1 +
      3 * u * t * t * p2 +
      t * t * t * p3
    );
  }

  // Перетворення вузлів у C1-гладкий сплайн Catmull-Rom -> кубічні Безьє без жодного гострого зламу
  function catmullRomToSegments(pts, yJitter) {
    const segs = [];
    for (let i = 0; i < pts.length - 1; i++) {
      const p0 = pts[Math.max(0, i - 1)];
      const p1 = pts[i];
      const p2 = pts[i + 1];
      const p3 = pts[Math.min(pts.length - 1, i + 2)];

      const j1 = yJitter ? yJitter[i] : 0;
      const j2 = yJitter ? yJitter[i + 1] : 0;

      const cp1x = p1.x + (p2.x - p0.x) / 6;
      const cp1y = p1.y + j1 + (p2.y - p0.y) / 6;
      const cp2x = p2.x - (p3.x - p1.x) / 6;
      const cp2y = p2.y + j2 - (p3.y - p1.y) / 6;

      segs.push({
        x0: p1.x,
        y0: p1.y + j1,
        cp1x,
        cp1y,
        cp2x,
        cp2y,
        x3: p2.x,
        y3: p2.y + j2,
      });
    }
    return segs;
  }

  function segmentsToPath(segs) {
    if (!segs.length) return "";
    let d = `M ${segs[0].x0.toFixed(1)} ${segs[0].y0.toFixed(1)}`;
    for (let i = 0; i < segs.length; i++) {
      const s = segs[i];
      d += ` C ${s.cp1x.toFixed(1)} ${s.cp1y.toFixed(1)}, ${s.cp2x.toFixed(1)} ${s.cp2y.toFixed(1)}, ${s.x3.toFixed(1)} ${s.y3.toFixed(1)}`;
    }
    return d;
  }

  // ==================== ЖИВА ПЛАВНА ГІРЛЯНДА ЗА КРАЇ ЕКРАНА ====================
  function buildOrganicGarlandSvg(width) {
    const safeW = Math.max(320, Math.round(width || 1440));
    const totalH = 44;
    const midY = 22;
    const rng = createRng(20261203);

    // Опорні вузли починаються і закінчуються далеко за краями екрана, плавно завертаючи вгору
    const pts = [
      { x: -72, y: 4 },
      { x: -16, y: midY - 6 },
    ];

    let curX = 70 + rng() * 65;
    let dir = 1;
    while (curX < safeW - 60) {
      const amp = 4.5 + rng() * 6.5;
      pts.push({
        x: curX,
        y: midY + amp * dir,
      });
      curX += 115 + rng() * 95;
      dir = rng() > 0.2 ? -dir : dir;
    }

    pts.push({ x: safeW + 16, y: midY - 6 });
    pts.push({ x: safeW + 72, y: 4 });

    // Другий дріт м'яко переплітається навколо основного сплайна
    const twinJitter = pts.map((_, idx) => {
      if (idx === 0 || idx === pts.length - 1) return 0;
      return (idx % 2 === 0 ? 1 : -1) * (1.2 + rng() * 1.4);
    });

    const mainSegs = catmullRomToSegments(pts, null);
    const twinSegs = catmullRomToSegments(pts, twinJitter);
    const mainPath = segmentsToPath(mainSegs);
    const twinPath = segmentsToPath(twinSegs);

    const tones = ["#FFFDF5", "#FEF3C7", "#FDE68A", "#FFF9DB"];
    let bulbsMarkup = "";
    let bIdx = 0;

    let nextLampX = -10;
    for (let s = 0; s < mainSegs.length; s++) {
      const seg = mainSegs[s];
      const samples = 28;
      for (let k = 0; k <= samples; k++) {
        const t = k / samples;
        const px = cubicAt(seg.x0, seg.cp1x, seg.cp2x, seg.x3, t);
        if (px < nextLampX || px > safeW + 12) continue;

        const py = cubicAt(seg.y0, seg.cp1y, seg.cp2y, seg.y3, t);
        const cls = "vsp-fairy-bulb--" + ((bIdx % 5) + 1);
        bIdx++;

        const angleRoll = rng();
        let angleDeg;
        if (angleRoll < 0.28) {
          angleDeg = 140 + rng() * 80;
        } else if (angleRoll < 0.56) {
          angleDeg = -38 + rng() * 76;
        } else if (angleRoll < 0.78) {
          angleDeg = 42 + rng() * 68;
        } else {
          angleDeg = -(42 + rng() * 68);
        }

        const stemLen = 2.4 + rng() * 2.8;
        const bulbRx = 1.45 + rng() * 0.35;
        const bulbRy = 2.5 + rng() * 0.65;
        const haloR = 5.6 + rng() * 1.6;
        const tone = tones[Math.floor(rng() * tones.length)];

        bulbsMarkup += `
          <g class="vsp-fairy-bulb ${cls}" transform="translate(${px.toFixed(1)} ${py.toFixed(1)}) rotate(${angleDeg.toFixed(1)})">
            <line x1="0" y1="0" x2="0" y2="${stemLen.toFixed(1)}" stroke="#9C8B6E" stroke-width="0.75" stroke-linecap="round" />
            <rect x="-1" y="${(stemLen - 0.3).toFixed(1)}" width="2" height="1.5" rx="0.5" fill="#A69474" />
            <circle cx="0" cy="${(stemLen + bulbRy * 0.85).toFixed(1)}" r="${haloR.toFixed(1)}" fill="url(#vspFairyGlow)" />
            <ellipse cx="0" cy="${(stemLen + bulbRy * 0.85).toFixed(1)}" rx="${bulbRx.toFixed(2)}" ry="${bulbRy.toFixed(2)}" fill="${tone}" stroke="#F59E0B" stroke-width="0.55" />
          </g>
        `;

        const step = rng() < 0.18 ? 17 + rng() * 7 : 26 + rng() * 19;
        nextLampX = px + step;
      }
    }

    return `
      <svg viewBox="0 0 ${safeW} ${totalH}" preserveAspectRatio="none" aria-hidden="true">
        <defs>
          <radialGradient id="vspFairyGlow" cx="50%" cy="50%" r="50%">
            <stop offset="0%" stop-color="#FBBF24" stop-opacity="0.78" />
            <stop offset="50%" stop-color="#F59E0B" stop-opacity="0.24" />
            <stop offset="100%" stop-color="#F59E0B" stop-opacity="0" />
          </radialGradient>
        </defs>
        <path d="${twinPath}" fill="none" stroke="rgba(166, 148, 114, 0.45)" stroke-width="0.85" stroke-linecap="round" />
        <path d="${mainPath}" fill="none" stroke="rgba(148, 129, 96, 0.78)" stroke-width="1.2" stroke-linecap="round" />
        ${bulbsMarkup}
      </svg>
    `;
  }

  function positionGarland(headerDesk) {
    if (!garlandEl || !headerDesk) return;
    const divider = headerDesk.querySelector(".nav-border-inside");
    if (divider) {
      const hRect = headerDesk.getBoundingClientRect();
      const dRect = divider.getBoundingClientRect();
      if (dRect.height > 0 && hRect.height > 0) {
        garlandEl.style.top = (dRect.bottom - hRect.top - 22).toFixed(1) + "px";
      }
    }
  }

  // ==================== ІНТЕРАКТИВНІ ІГРАШКИ-МАЯТНИКИ ====================
  function buildTreeSvg() {
    return `
      <svg viewBox="0 0 80 185" fill="none" aria-hidden="true">
        <defs>
          <linearGradient id="vspSageTree" x1="22%" y1="15%" x2="82%" y2="85%">
            <stop offset="0%" stop-color="#BCE0CA" />
            <stop offset="45%" stop-color="#87B99D" />
            <stop offset="100%" stop-color="#55896D" />
          </linearGradient>
          <radialGradient id="vspPearlDrop" cx="36%" cy="32%" r="68%">
            <stop offset="0%" stop-color="#FFFDF9" />
            <stop offset="55%" stop-color="#F2D7BE" />
            <stop offset="100%" stop-color="#C9A283" />
          </radialGradient>
          <linearGradient id="vspGoldStar" x1="15%" y1="10%" x2="85%" y2="90%">
            <stop offset="0%" stop-color="#FEF08A" />
            <stop offset="50%" stop-color="#EAB308" />
            <stop offset="100%" stop-color="#A16207" />
          </linearGradient>
        </defs>
        <line x1="40" y1="0" x2="40" y2="80" stroke="#C59B38" stroke-width="1.6" />
        <circle cx="40" cy="80" r="2.2" fill="none" stroke="#C59B38" stroke-width="1.3" />
        <g class="vsp-ornament-hit">
          <rect x="6" y="74" width="68" height="106" fill="transparent" />
          <polygon points="40,76 42.8,83 50,83.4 44.3,87.8 46.2,94.8 40,90.6 33.8,94.8 35.7,87.8 30,83.4 37.2,83" fill="url(#vspGoldStar)" stroke="#A16207" stroke-width="0.6" stroke-linejoin="round" />
          <circle cx="40" cy="164" r="10.5" fill="url(#vspPearlDrop)" />
          <ellipse cx="36.5" cy="161" rx="3" ry="2.2" transform="rotate(-22 36.5 161)" fill="#FFFFFF" opacity="0.82" />
          <path d="M40 93
                   C44 97 49 104 53 108 C54.5 109.5 52.5 111.5 49.5 111.5
                   C54 115 60 121 63 125 C64.5 127 62 129 58 129
                   C63 133 68 139 71 143 C72.5 145.5 69.5 148 64 148
                   C68 152 72 156 73.5 159 C74.5 161.5 68 163 59 162.5
                   C52 162 46 160.5 40 160.5
                   C34 160.5 28 162 21 162.5
                   C12 163 5.5 161.5 6.5 159
                   C8 156 12 152 16 148
                   C10.5 148 7.5 145.5 9 143
                   C12 139 17 133 22 129
                   C18 129 15.5 127 17 125
                   C20 121 26 115 30.5 111.5
                   C27.5 111.5 25.5 109.5 27 108
                   C31 104 36 97 40 93 Z"
                fill="url(#vspSageTree)" />
          <path d="M43 99 Q48 105 50 108" stroke="#FFFFFF" stroke-width="2" stroke-linecap="round" opacity="0.55" />
          <path d="M49 116 Q56 121 59 125" stroke="#FFFFFF" stroke-width="2.2" stroke-linecap="round" opacity="0.52" />
          <path d="M55 134 Q63 139 67 143" stroke="#FFFFFF" stroke-width="2.4" stroke-linecap="round" opacity="0.5" />
          <path d="M59 152 Q66 156 69 159" stroke="#FFFFFF" stroke-width="2.3" stroke-linecap="round" opacity="0.48" />
          <circle cx="33" cy="118" r="2.6" fill="#FDE68A" stroke="#CA8A04" stroke-width="0.6" />
          <circle cx="33" cy="118" r="1" fill="#FFFFFF" opacity="0.9" />
          <circle cx="49" cy="133" r="2.5" fill="#BFDBFE" stroke="#60A5FA" stroke-width="0.6" />
          <circle cx="49" cy="133" r="0.9" fill="#FFFFFF" opacity="0.9" />
          <circle cx="27" cy="149" r="2.7" fill="#FDE68A" stroke="#CA8A04" stroke-width="0.6" />
          <circle cx="27" cy="149" r="1" fill="#FFFFFF" opacity="0.9" />
          <circle cx="54" cy="151" r="2.5" fill="#FED7AA" stroke="#D97706" stroke-width="0.6" />
          <circle cx="54" cy="151" r="0.9" fill="#FFFFFF" opacity="0.9" />
        </g>
      </svg>
    `;
  }

  function buildBaubleSvg(variant) {
    if (variant === "crimson") {
      return `
        <svg viewBox="0 0 60 120" fill="none" aria-hidden="true">
          <defs>
            <radialGradient id="vspCrimsonBall" cx="35%" cy="30%" r="68%">
              <stop offset="0%" stop-color="#FCA5A5" />
              <stop offset="28%" stop-color="#DC2626" />
              <stop offset="72%" stop-color="#881313" />
              <stop offset="100%" stop-color="#450A0A" />
            </radialGradient>
          </defs>
          <line x1="30" y1="0" x2="30" y2="54" stroke="#D4AF37" stroke-width="1.3" />
          <g class="vsp-ornament-hit">
            <circle cx="30" cy="84" r="28" fill="transparent" />
            <circle cx="30" cy="54" r="2.3" fill="none" stroke="#D4AF37" stroke-width="1.3" />
            <rect x="25" y="55.5" width="10" height="5" rx="1.4" fill="#B45309" />
            <circle cx="30" cy="84" r="23.5" fill="url(#vspCrimsonBall)" />
            <ellipse cx="21.5" cy="74" rx="6.2" ry="4" transform="rotate(-32 21.5 74)" fill="#FFFFFF" opacity="0.62" />
            <circle cx="39" cy="95" r="2" fill="#FCA5A5" opacity="0.35" />
          </g>
        </svg>
      `;
    }
    if (variant === "white") {
      return `
        <svg viewBox="0 0 60 116" fill="none" aria-hidden="true">
          <defs>
            <radialGradient id="vspWhiteBall" cx="34%" cy="30%" r="70%">
              <stop offset="0%" stop-color="#FFFFFF" />
              <stop offset="55%" stop-color="#F1F5F9" />
              <stop offset="100%" stop-color="#CBD5E1" />
            </radialGradient>
          </defs>
          <line x1="30" y1="0" x2="30" y2="50" stroke="#D4AF37" stroke-width="1.3" />
          <g class="vsp-ornament-hit">
            <circle cx="30" cy="79" r="27" fill="transparent" />
            <circle cx="30" cy="50" r="2.2" fill="none" stroke="#D4AF37" stroke-width="1.3" />
            <rect x="25.5" y="51.5" width="9" height="4.8" rx="1.3" fill="#CA8A04" />
            <circle cx="30" cy="79" r="22.5" fill="url(#vspWhiteBall)" stroke="#E2E8F0" stroke-width="0.6" />
            <ellipse cx="22" cy="70" rx="5.5" ry="3.4" transform="rotate(-30 22 70)" fill="#FFFFFF" opacity="0.9" />
            <polygon points="36,75 37.1,77.6 39.8,77.8 37.7,79.5 38.4,82.2 36,80.7 33.6,82.2 34.3,79.5 32.2,77.8 34.9,77.6" fill="#D4AF37" />
          </g>
        </svg>
      `;
    }
    return `
      <svg viewBox="0 0 64 136" fill="none" aria-hidden="true">
        <defs>
          <radialGradient id="vspForestBall" cx="35%" cy="30%" r="68%">
            <stop offset="0%" stop-color="#6EE7B7" />
            <stop offset="28%" stop-color="#15803D" />
            <stop offset="72%" stop-color="#14532D" />
            <stop offset="100%" stop-color="#052E16" />
          </radialGradient>
        </defs>
        <line x1="32" y1="0" x2="32" y2="66" stroke="#D4AF37" stroke-width="1.3" />
        <g class="vsp-ornament-hit">
          <circle cx="32" cy="96" r="28" fill="transparent" />
          <circle cx="32" cy="66" r="2.3" fill="none" stroke="#D4AF37" stroke-width="1.3" />
          <rect x="27" y="67.5" width="10" height="5" rx="1.4" fill="#B45309" />
          <circle cx="32" cy="96" r="24" fill="url(#vspForestBall)" />
          <ellipse cx="23.5" cy="86" rx="6" ry="3.8" transform="rotate(-32 23.5 86)" fill="#FFFFFF" opacity="0.52" />
          <polygon points="41,94 42,96.2 44.3,96.4 42.5,97.9 43.1,100.2 41,98.9 38.9,100.2 39.5,97.9 37.7,96.4 40,96.2" fill="#FDE68A" opacity="0.88" />
        </g>
      </svg>
    `;
  }

  let garlandEl = null;
  let ornamentsWrap = null;
  const ornamentStates = [];

  function syncFloatingLangClass() {
    if (!ornamentsWrap) return;
    if (document.getElementById("custom-lang-switcher")) {
      ornamentsWrap.classList.add("has-floating-lang");
    }
  }

  function registerOrnamentPhysics(el, restPhase) {
    const hitEl = el.querySelector(".vsp-ornament-hit");
    if (!hitEl) return;

    const state = {
      el,
      angle: 0,
      vel: 0,
      dragging: false,
      pointerId: null,
      pivotX: 0,
      pivotY: 0,
      movedDist: 0,
      startX: 0,
      restPhase,
    };

    hitEl.addEventListener("pointerenter", () => {
      if (!state.dragging && isActive) {
        const dir = state.vel >= 0 ? 1 : -1;
        state.vel += dir * 0.013;
      }
    });

    hitEl.addEventListener("pointerdown", (e) => {
      if (!isActive) return;
      e.preventDefault();
      state.dragging = true;
      state.pointerId = e.pointerId;
      state.movedDist = 0;
      state.startX = e.clientX;
      el.classList.add("is-dragging");

      const parent = el.offsetParent || el.parentElement;
      const pRect = parent.getBoundingClientRect();
      state.pivotX = pRect.left + el.offsetLeft + el.offsetWidth / 2;
      state.pivotY = pRect.top + el.offsetTop;

      if (hitEl.setPointerCapture) {
        try {
          hitEl.setPointerCapture(e.pointerId);
        } catch (_) {}
      }
    });

    hitEl.addEventListener("pointermove", (e) => {
      if (!state.dragging || e.pointerId !== state.pointerId) return;
      state.movedDist = Math.max(state.movedDist, Math.abs(e.clientX - state.startX));

      const dx = e.clientX - state.pivotX;
      const dy = Math.max(28, e.clientY - state.pivotY);
      const targetAngle = Math.max(-0.78, Math.min(0.78, -Math.atan2(dx, dy)));
      const prevAngle = state.angle;
      state.angle = prevAngle + (targetAngle - prevAngle) * 0.34;
      state.vel = Math.max(-0.04, Math.min(0.04, (state.angle - prevAngle) * 0.32));
    });

    const stopDrag = (e) => {
      if (!state.dragging || e.pointerId !== state.pointerId) return;
      state.dragging = false;
      el.classList.remove("is-dragging");
      if (state.movedDist < 5) {
        state.vel += (Math.random() > 0.5 ? 1 : -1) * 0.036;
      }
      state.pointerId = null;
    };

    hitEl.addEventListener("pointerup", stopDrag);
    hitEl.addEventListener("pointercancel", stopDrag);

    ornamentStates.push(state);
  }

  function mountHeaderDecor(headerDesk) {
    if (!headerDesk || headerDesk.querySelector(".vsp-winter-garland")) return;

    garlandEl = document.createElement("div");
    garlandEl.className = "vsp-winter-garland";
    garlandEl.setAttribute("aria-hidden", "true");
    headerDesk.appendChild(garlandEl);
    positionGarland(headerDesk);
    garlandEl.innerHTML = buildOrganicGarlandSvg(
      garlandEl.clientWidth || headerDesk.clientWidth || window.innerWidth
    );

    ornamentsWrap = document.createElement("div");
    ornamentsWrap.className = "vsp-winter-ornaments";

    const specs = [
      { cls: "vsp-ornament--crimson", svg: buildBaubleSvg("crimson"), phase: 0.4 },
      { cls: "vsp-ornament--tree", svg: buildTreeSvg(), phase: 1.7 },
      { cls: "vsp-ornament--white", svg: buildBaubleSvg("white"), phase: 3.1 },
      { cls: "vsp-ornament--green", svg: buildBaubleSvg("green"), phase: 4.5 },
    ];

    specs.forEach((item) => {
      const orn = document.createElement("div");
      orn.className = "vsp-ornament " + item.cls;
      orn.title = "Потягніть або натисніть, щоб розгойдати";
      orn.innerHTML = item.svg;
      ornamentsWrap.appendChild(orn);
      registerOrnamentPhysics(orn, item.phase);
    });

    headerDesk.appendChild(ornamentsWrap);
    syncFloatingLangClass();
    setTimeout(syncFloatingLangClass, 150);
  }

  function setupHeaderObserver() {
    const directDesk = document.querySelector(".header-desk");
    if (directDesk) {
      mountHeaderDecor(directDesk);
      return;
    }

    const headerContainer = document.getElementById("header-container");
    if (!headerContainer) return;

    const observer = new MutationObserver(() => {
      const desk = headerContainer.querySelector(".header-desk");
      if (desk) {
        mountHeaderDecor(desk);
        observer.disconnect();
      }
    });
    observer.observe(headerContainer, { childList: true, subtree: true });
  }

  // ==================== АЖУРНІ СНІЖИНКИ (OFFSCREEN SPRITES) ====================
  function createSnowflakeSprites() {
    const size = 48;
    const center = size / 2;
    const sprites = [];

    for (let variant = 0; variant < 4; variant++) {
      const off = document.createElement("canvas");
      off.width = size;
      off.height = size;
      const octx = off.getContext("2d");
      if (!octx) continue;

      octx.translate(center, center);
      octx.lineCap = "round";
      octx.lineJoin = "round";

      octx.shadowColor = "rgba(96, 165, 220, 0.45)";
      octx.shadowBlur = 3;
      octx.strokeStyle = "#76B2DE";
      octx.fillStyle = "#FFFFFF";

      const armLen = 17;
      for (let i = 0; i < 6; i++) {
        octx.save();
        octx.rotate((i * Math.PI) / 3);

        octx.lineWidth = variant === 2 ? 1.5 : 1.9;
        octx.beginPath();
        octx.moveTo(0, 0);
        octx.lineTo(0, -armLen);
        octx.stroke();

        octx.lineWidth = 1.4;
        if (variant === 0 || variant === 3) {
          octx.beginPath();
          octx.moveTo(-4.5, -9.5);
          octx.lineTo(0, -6);
          octx.lineTo(4.5, -9.5);
          octx.moveTo(-3.5, -14.5);
          octx.lineTo(0, -11.5);
          octx.lineTo(3.5, -14.5);
          octx.stroke();
        }
        if (variant === 1) {
          octx.beginPath();
          octx.moveTo(-5, -11);
          octx.lineTo(0, -7);
          octx.lineTo(5, -11);
          octx.stroke();
          octx.beginPath();
          octx.arc(0, -armLen, 1.8, 0, Math.PI * 2);
          octx.fill();
          octx.stroke();
        }
        if (variant === 2) {
          octx.beginPath();
          octx.moveTo(-4, -10);
          octx.lineTo(0, -13);
          octx.lineTo(4, -10);
          octx.lineTo(0, -7);
          octx.closePath();
          octx.stroke();
        }

        octx.strokeStyle = "#FFFFFF";
        octx.lineWidth = 0.8;
        octx.beginPath();
        octx.moveTo(0, -2);
        octx.lineTo(0, -(armLen - 2));
        octx.stroke();

        octx.restore();
      }

      octx.beginPath();
      octx.arc(0, 0, variant === 3 ? 2.4 : 1.8, 0, Math.PI * 2);
      octx.fillStyle = "#E0F2FE";
      octx.fill();

      sprites.push(off);
    }

    return sprites;
  }

  // ==================== ПОЛОТНО 3D-СНІЖИНОК ТА КУЧУГУР ====================
  const snowLayer = document.createElement("div");
  snowLayer.className = "vsp-winter-layer";
  snowLayer.setAttribute("aria-hidden", "true");

  const canvas = document.createElement("canvas");
  canvas.className = "vsp-winter-snow";
  snowLayer.appendChild(canvas);

  const ctx = canvas.getContext("2d");
  const sprites = createSnowflakeSprites();
  let flakes = [];
  let driftHeights = [];
  const DRIFT_STEP = 8;
  let rafId = null;
  let viewW = window.innerWidth;
  let viewH = window.innerHeight;
  let lastWidthForGarland = viewW;
  let tickTime = 0;

  function initDrifts(width) {
    const count = Math.ceil(width / DRIFT_STEP) + 2;
    const isMobile = width < 768;
    const baseMax = isMobile ? 6 : 9;
    driftHeights = new Array(count);

    for (let i = 0; i < count; i++) {
      const x = i * DRIFT_STEP;
      const wave1 = Math.sin(x * 0.011) * 0.5 + 0.5;
      const wave2 = Math.sin(x * 0.027 + 1.4) * 0.5 + 0.5;
      driftHeights[i] = 2 + (wave1 * 0.65 + wave2 * 0.35) * baseMax;
    }
  }

  function depositSnow(x, amount) {
    if (driftHeights.length === 0) return;
    const maxCap = viewW < 768 ? WINTER_CONFIG.maxDriftMobile : WINTER_CONFIG.maxDriftDesktop;
    const centerIdx = Math.round(x / DRIFT_STEP);
    const radius = 5;

    for (let offset = -radius; offset <= radius; offset++) {
      const idx = centerIdx + offset;
      if (idx < 0 || idx >= driftHeights.length) continue;
      const weight = Math.exp(-(offset * offset) / 7);
      driftHeights[idx] = Math.min(maxCap, driftHeights[idx] + amount * weight);
    }
  }

  function drawDrifts() {
    if (!ctx || driftHeights.length < 2) return;

    const maxH = viewW < 768 ? WINTER_CONFIG.maxDriftMobile : WINTER_CONFIG.maxDriftDesktop;
    const grad = ctx.createLinearGradient(0, viewH - maxH - 6, 0, viewH);
    grad.addColorStop(0, "rgba(255, 255, 255, 0.96)");
    grad.addColorStop(0.55, "rgba(235, 246, 255, 0.92)");
    grad.addColorStop(1, "rgba(216, 236, 252, 0.92)");

    ctx.save();
    ctx.beginPath();
    ctx.moveTo(0, viewH);
    ctx.lineTo(0, viewH - driftHeights[0]);

    for (let i = 0; i < driftHeights.length - 1; i++) {
      const x1 = i * DRIFT_STEP;
      const y1 = viewH - driftHeights[i];
      const x2 = (i + 1) * DRIFT_STEP;
      const y2 = viewH - driftHeights[i + 1];
      ctx.quadraticCurveTo(x1, y1, (x1 + x2) / 2, (y1 + y2) / 2);
    }

    const lastIdx = driftHeights.length - 1;
    ctx.lineTo(lastIdx * DRIFT_STEP, viewH - driftHeights[lastIdx]);
    ctx.lineTo(viewW + DRIFT_STEP, viewH);
    ctx.closePath();

    ctx.fillStyle = grad;
    ctx.fill();

    ctx.beginPath();
    ctx.moveTo(0, viewH - driftHeights[0]);
    for (let i = 0; i < driftHeights.length - 1; i++) {
      const x1 = i * DRIFT_STEP;
      const y1 = viewH - driftHeights[i];
      const x2 = (i + 1) * DRIFT_STEP;
      const y2 = viewH - driftHeights[i + 1];
      ctx.quadraticCurveTo(x1, y1, (x1 + x2) / 2, (y1 + y2) / 2);
    }
    ctx.strokeStyle = "rgba(130, 184, 226, 0.55)";
    ctx.lineWidth = 1.4;
    ctx.stroke();
    ctx.restore();
  }

  function createFlake(startRandomY) {
    const isSmall = viewW < 768;
    const size = isSmall ? 12 + Math.random() * 7 : 14 + Math.random() * 10;
    return {
      x: Math.random() * viewW,
      y: startRandomY ? Math.random() * (viewH - 30) : -24 - Math.random() * 40,
      size,
      speedY: 0.24 + Math.random() * 0.32,
      swayAmp: 0.14 + Math.random() * 0.28,
      swayPhase: Math.random() * Math.PI * 2,
      swaySpeed: 0.006 + Math.random() * 0.009,
      rot: Math.random() * Math.PI * 2,
      rotSpeed: (Math.random() - 0.5) * 0.008,
      tiltPhase: Math.random() * Math.PI * 2,
      tiltSpeed: 0.014 + Math.random() * 0.02,
      tiltAxis: Math.random() * Math.PI,
      alpha: 0.58 + Math.random() * 0.34,
      spriteIdx: Math.floor(Math.random() * Math.max(1, sprites.length)),
    };
  }

  function resizeCanvas() {
    viewW = window.innerWidth;
    viewH = window.innerHeight;
    const dpr = Math.min(window.devicePixelRatio || 1, 2);
    canvas.width = Math.floor(viewW * dpr);
    canvas.height = Math.floor(viewH * dpr);
    if (ctx) {
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    }

    initDrifts(viewW);

    const targetCount =
      viewW < 768 ? WINTER_CONFIG.mobileFlakes : WINTER_CONFIG.desktopFlakes;
    if (flakes.length === 0) {
      for (let i = 0; i < targetCount; i++) {
        flakes.push(createFlake(true));
      }
    } else if (flakes.length > targetCount) {
      flakes = flakes.slice(0, targetCount);
    } else {
      while (flakes.length < targetCount) {
        flakes.push(createFlake(true));
      }
    }

    if (garlandEl) {
      const desk = document.querySelector(".header-desk");
      positionGarland(desk);
      if (Math.abs(viewW - lastWidthForGarland) > 28) {
        lastWidthForGarland = viewW;
        garlandEl.innerHTML = buildOrganicGarlandSvg(
          garlandEl.clientWidth || (desk ? desk.clientWidth : viewW)
        );
      }
    }
  }

  function stepOrnaments() {
    for (let i = 0; i < ornamentStates.length; i++) {
      const s = ornamentStates[i];
      if (!s.dragging) {
        const breeze = Math.sin(tickTime * 0.014 + s.restPhase) * 0.00028;
        const acc = -0.0095 * Math.sin(s.angle) - 0.022 * s.vel + breeze;
        s.vel += acc;
        s.angle += s.vel;
      }
      const deg = (s.angle * 180) / Math.PI;
      s.el.style.transform = `rotate(${deg.toFixed(2)}deg)`;
    }
  }

  function tickFrame() {
    if (!isActive || document.hidden || !ctx) {
      rafId = null;
      return;
    }

    tickTime++;
    stepOrnaments();
    ctx.clearRect(0, 0, viewW, viewH);

    for (let i = 0; i < flakes.length; i++) {
      const f = flakes[i];
      f.swayPhase += f.swaySpeed;
      f.y += f.speedY;
      f.x += Math.sin(f.swayPhase) * f.swayAmp;
      f.rot += f.rotSpeed;
      f.tiltPhase += f.tiltSpeed;

      const bucket = Math.max(
        0,
        Math.min(driftHeights.length - 1, Math.round(f.x / DRIFT_STEP))
      );
      const groundY = viewH - (driftHeights[bucket] || 4);

      if (f.y >= groundY - f.size * 0.2) {
        depositSnow(f.x, 0.38);
        flakes[i] = createFlake(false);
        continue;
      }

      if (f.x < -24) f.x = viewW + 20;
      if (f.x > viewW + 24) f.x = -20;

      const sprite = sprites[f.spriteIdx];
      if (sprite) {
        const flip = Math.cos(f.tiltPhase);
        const scaleX = (flip >= 0 ? 1 : -1) * Math.max(0.18, Math.abs(flip));
        const shimmer = 0.72 + 0.28 * Math.abs(flip);

        ctx.save();
        ctx.globalAlpha = f.alpha * shimmer;
        ctx.translate(f.x, f.y);
        ctx.rotate(f.rot);
        ctx.scale(scaleX, 1);
        ctx.rotate(f.tiltAxis);
        ctx.drawImage(sprite, -f.size / 2, -f.size / 2, f.size, f.size);
        ctx.restore();
      }
    }

    drawDrifts();
    rafId = window.requestAnimationFrame(tickFrame);
  }

  function startAnimation() {
    if (!rafId && isActive && !document.hidden) {
      rafId = window.requestAnimationFrame(tickFrame);
    }
  }

  function stopAnimation() {
    if (rafId) {
      window.cancelAnimationFrame(rafId);
      rafId = null;
    }
    if (ctx) {
      ctx.clearRect(0, 0, viewW, viewH);
    }
  }

  // ==================== УНІВЕРСАЛЬНА КНОПКА-СНІЖИНКА ВМИКАННЯ / ВИМИКАННЯ ====================
  const toggleBtn = document.createElement("button");
  toggleBtn.type = "button";
  toggleBtn.className = "vsp-winter-toggle";
  toggleBtn.innerHTML = `
    <svg class="vsp-winter-toggle-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
      <g>
        <line x1="12" y1="2.5" x2="12" y2="21.5"></line>
        <polyline points="9.2 5.2 12 8 14.8 5.2"></polyline>
        <polyline points="9.2 18.8 12 16 14.8 18.8"></polyline>
      </g>
      <g transform="rotate(60 12 12)">
        <line x1="12" y1="2.5" x2="12" y2="21.5"></line>
        <polyline points="9.2 5.2 12 8 14.8 5.2"></polyline>
        <polyline points="9.2 18.8 12 16 14.8 18.8"></polyline>
      </g>
      <g transform="rotate(120 12 12)">
        <line x1="12" y1="2.5" x2="12" y2="21.5"></line>
        <polyline points="9.2 5.2 12 8 14.8 5.2"></polyline>
        <polyline points="9.2 18.8 12 16 14.8 18.8"></polyline>
      </g>
      <line class="vsp-winter-slash" x1="4" y1="20" x2="20" y2="4" stroke-width="2.1"></line>
    </svg>
  `;

  function updateToggleUi() {
    const label = isActive
      ? "Вимкнути новорічне оформлення"
      : "Увімкнути новорічне оформлення";
    toggleBtn.setAttribute("aria-pressed", isActive ? "true" : "false");
    toggleBtn.setAttribute("aria-label", label);
    toggleBtn.setAttribute("title", label);
  }

  toggleBtn.addEventListener("click", () => {
    isActive = !isActive;
    document.documentElement.classList.toggle("vsp-winter-off", !isActive);
    try {
      localStorage.setItem(STORAGE_KEY, isActive ? "on" : "off");
    } catch (_) {}
    updateToggleUi();
    if (isActive) {
      startAnimation();
    } else {
      stopAnimation();
    }
  });

  function init() {
    document.body.appendChild(snowLayer);
    document.body.appendChild(toggleBtn);
    updateToggleUi();
    setupHeaderObserver();
    resizeCanvas();
    if (isActive) {
      startAnimation();
    }

    window.addEventListener("resize", resizeCanvas);
    document.addEventListener("visibilitychange", () => {
      if (document.hidden) {
        stopAnimation();
      } else if (isActive) {
        startAnimation();
      }
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
