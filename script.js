/* ====================================================
   BEA PILATES – Fő JavaScript fájl
   ==================================================== */


/* ====================================================
   1. ÓRÁK BETÖLTÉSE A SZERVERRŐL
   Az órarend, az árak és a szabad helyek az adatbázisban vannak.
   ==================================================== */

let SESSIONS = [];

async function loadSessions() {
  const res = await fetch("api/orarend.php");
  if (!res.ok) throw new Error("Órarend hiba: " + res.status);
  SESSIONS = await res.json();
}

// Bérletes link: orarend.html#berlet=KÓD
const PASS_TOKEN = new URLSearchParams(window.location.hash.slice(1)).get("berlet");

const BOOKING_ERRORS = {
  full:         "Sajnos közben elfogyott a szabad hely ezen az órán.",
  closed:       "Erre az órára már nem lehet foglalni.",
  bad_contact:  "Kérlek ellenőrizd a neved és az email címed!",
  pass_invalid: "Ez a bérlet nem érvényes. Kérlek egyeztess Beával!",
  pass_expired: "A bérleted az óra napján már nem érvényes.",
  too_many:     "Ezzel az email címmel ma már sok foglalás érkezett. Kérlek írj vagy hívd fel Beát!",
  no_consent:   "Kérlek pipáld be a gomb feletti nyilatkozatot!",
  pass_empty:   "Nincs elég alkalom a bérleteden.",
  card_off:     "Az online fizetés most nem érhető el. Kérlek válaszd a helyben fizetést!",
  card_late:    "Ez az óra hamarosan kezdődik, ezért már csak helyben tudsz fizetni.",
  pay_failed:   "A fizetési oldal most nem nyílt meg, ezért nem foglaltunk le semmit. Kérlek próbáld újra, vagy válaszd a helyben fizetést!",
  pay_closed:   "Ennek a fizetésnek lejárt az ideje. Kérlek kezdd újra!",
};


/* ====================================================
   2. ONLINE FIZETÉS
   A választás csak akkor látszik, ha a szerveren be van állítva.
   ==================================================== */

const ONLINE_OPTIONS = document.querySelectorAll("[data-online-payment]");

if (ONLINE_OPTIONS.length) {
  fetch("api/fizetes.php").then(res => res.json()).then(state => {
    if (!state.online) return;
    ONLINE_OPTIONS.forEach(option => {
      option.style.display = "";
      if (state.test) option.querySelector(".payment-label")?.append(" – próba");
    });
  }).catch(err => console.error(err));
}

// A fizetési oldalról a böngésző Vissza gombjával visszatérve az űrlap ne maradjon félbehagyva.
addEventListener("pageshow", e => {
  if (e.persisted && document.querySelector(".modal-overlay.open")) location.reload();
});


/* ====================================================
   3. ÓRAREND MEGJELENÍTÉS + SZŰRÉS
   ==================================================== */

let activeFilter = "all";
let selectedSession = null;
let requestKey = null;

const HU_DAYS   = ["vasárnap","hétfő","kedd","szerda","csütörtök","péntek","szombat"];
const HU_MONTHS = ["január","február","március","április","május","június","július","augusztus","szeptember","október","november","december"];

function formatDate(dateStr) {
  const d = new Date(dateStr + "T00:00:00");
  return `${d.getFullYear()}. ${HU_MONTHS[d.getMonth()]} ${d.getDate()}., ${HU_DAYS[d.getDay()]}`;
}

function formatHUF(amount) {
  return amount.toLocaleString("hu-HU") + " Ft";
}

function buildFilterButtons() {
  const row = document.getElementById("filterRow");
  if (!row) return;
  const locations = [...new Set(SESSIONS.map(s => s.location))];

  locations.forEach(loc => {
    const btn = document.createElement("button");
    btn.className = "filter-btn";
    btn.textContent = loc;
    btn.onclick = () => filterSessions(loc, btn);
    row.appendChild(btn);
  });
}

function filterSessions(filter, btn) {
  activeFilter = filter;
  document.querySelectorAll(".filter-btn").forEach(b => b.classList.remove("active"));
  if (btn) btn.classList.add("active");
  renderSessions();
}

function renderSessions() {
  const wrap = document.getElementById("sessionsList");
  if (!wrap) return;

  const now = new Date();
  const filtered = SESSIONS
    .filter(s => {
      const sessionDate = new Date(s.date + "T" + s.startTime);
      return sessionDate >= now && (activeFilter === "all" || s.location === activeFilter);
    })
    .sort((a, b) => (a.date + a.startTime).localeCompare(b.date + b.startTime));

  if (filtered.length === 0) {
    wrap.innerHTML = '<div class="empty-state">Jelenleg nincs meghirdetett óra.</div>';
    return;
  }

  const grouped = {};
  filtered.forEach(s => {
    if (!grouped[s.date]) grouped[s.date] = [];
    grouped[s.date].push(s);
  });

  wrap.innerHTML = "";
  Object.entries(grouped).forEach(([date, sessions]) => {
    const group = document.createElement("div");
    group.className = "day-group";
    group.innerHTML = `<div class="day-label">${formatDate(date)}</div>`;

    sessions.forEach(s => {
      const freeSpots = s.freeSpots;
      const isFull = freeSpots <= 0;
      const canBook = !isFull && !s.cancelled;
      const row = document.createElement("div");
      row.className = "session-row" + (s.cancelled ? " session-off" : "");
      row.innerHTML = `
        <div class="session-time">${s.startTime}</div>
        <div class="session-info">
          <div class="session-loc">${s.location}</div>
          <div class="session-meta">${s.durationMin} perc · ${formatHUF(s.priceHuf)}</div>
        </div>
        <div class="session-right">
          <span class="badge ${canBook ? "badge-free" : "badge-full"}" id="badge-${s.id}">
            ${s.cancelled ? "Ez az óra elmarad" : isFull ? "Megtelt" : freeSpots + " szabad hely"}
          </span>
          ${canBook ? `<button class="btn btn-primary btn-sm" onclick="openModal(${s.id})">Foglalás</button>` : ""}
        </div>
      `;
      group.appendChild(row);
    });

    wrap.appendChild(group);
  });
}

async function initTimetable() {
  try {
    await loadSessions();
  } catch (err) {
    console.error(err);
    document.getElementById("sessionsList").innerHTML =
      '<div class="empty-state">Az órarend most nem tölthető be. Kérlek próbáld újra később!</div>';
    return;
  }
  buildFilterButtons();
  const params = new URLSearchParams(window.location.search);
  const preFilter = params.get("helyszin");
  if (preFilter) {
    activeFilter = preFilter;
    document.querySelectorAll(".filter-btn").forEach(btn => {
      btn.classList.toggle("active", btn.textContent === preFilter);
    });
  }
  renderSessions();
}

if (document.getElementById("sessionsList")) initTimetable();


/* ====================================================
   4. FOGLALÁSI MODAL
   ==================================================== */

// A fizetési kötelezettséget a gombnak kell jeleznie (45/2014. Korm. rendelet 15. §).
const PASS_LABEL = "Megrendelés fizetési kötelezettséggel →";

function bookingLabel() {
  return document.getElementById("paymentPassRadio").checked
    ? "Foglalás a bérletemből →" : "Foglalás fizetési kötelezettséggel →";
}

document.querySelectorAll('input[name="payment"]').forEach(r => r.addEventListener("change", () => {
  const btn = document.getElementById("submitBtn");
  if (!btn.disabled) btn.textContent = bookingLabel();
}));

function newRequestKey() {
  return Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, "0")).join("");
}

function openModal(sessionId) {
  selectedSession = SESSIONS.find(s => s.id === sessionId);
  if (!selectedSession) return;

  const freeSpots = selectedSession.freeSpots;
  document.getElementById("modalSessionName").textContent = selectedSession.location;
  document.getElementById("modalSessionDetails").textContent =
    `${formatDate(selectedSession.date)} · ${selectedSession.startTime} · ${freeSpots} szabad hely · ${formatHUF(selectedSession.priceHuf)}`;

  // Bérletes fizetés csak bérletes linkről érkezve
  document.getElementById("paymentPass").style.display = PASS_TOKEN ? "flex" : "none";
  document.getElementById(PASS_TOKEN ? "paymentPassRadio" : "paymentCash").checked = true;

  // Egy űrlaphoz egy kulcs: a dupla kattintás sem foglal kétszer
  requestKey = newRequestKey();

  // Form reset
  ["fName","fEmail","fPhone","fNote"].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.value = "";
  });
  document.getElementById("successBox").style.display = "none";
  document.getElementById("submitBtn").disabled = false;
  document.getElementById("submitBtn").textContent = bookingLabel();

  document.getElementById("modalOverlay").classList.add("open");
  document.body.style.overflow = "hidden";
}

function closeModal() {
  document.getElementById("modalOverlay").classList.remove("open");
  document.body.style.overflow = "";
  selectedSession = null;
}

function closeModalOutside(e) {
  if (e.target === document.getElementById("modalOverlay")) closeModal();
}

document.addEventListener("keydown", e => { if (e.key === "Escape") closeModal(); });


/* ====================================================
   5. FOGLALÁS MENTÉSE
   ==================================================== */

async function submitBooking() {
  const name         = document.getElementById("fName").value.trim();
  const email        = document.getElementById("fEmail").value.trim();
  const usePass      = document.getElementById("paymentPassRadio").checked;
  const useCard      = document.getElementById("paymentCard").checked;

  if (!name || !email) {
    alert("Kérlek add meg a neved és email címed!");
    return;
  }

  const freeSpots = selectedSession.freeSpots;
  if (freeSpots < 1) {
    alert(BOOKING_ERRORS.full);
    return;
  }

  const btn = document.getElementById("submitBtn");
  btn.disabled = true;
  btn.textContent = "Küldés...";

  let result;
  try {
    const res = await fetch("api/foglalas.php", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        sessionId: selectedSession.id,
        requestKey, name, email,
        phone: document.getElementById("fPhone").value.trim(),
        note:  document.getElementById("fNote").value.trim(),
        passToken: usePass ? PASS_TOKEN : null,
        payment: useCard ? "card" : "cash",
      }),
    });
    result = await res.json();
    if (!res.ok) {
      btn.disabled = false;
      btn.textContent = bookingLabel();
      if (["pay_failed", "pay_closed"].includes(result.error)) requestKey = newRequestKey();
      alert(BOOKING_ERRORS[result.error] || "Hiba történt. Kérlek próbáld újra!");
      return;
    }
  } catch (err) {
    console.error("Foglalási hiba:", err);
    btn.disabled = false;
    btn.textContent = bookingLabel();
    alert("Hiba történt. Kérlek próbáld újra!");
    return;
  }

  if (result.payUrl) {
    btn.textContent = "Tovább a fizetéshez...";
    location.href = result.payUrl;
    return;
  }

  if (result.email) {
    document.getElementById("successBox").textContent =
      "✓ Köszönjük, a helyed le van foglalva! A visszaigazolást emailben küldjük. Ha pár percen belül nem látod, nézd meg a levélszemét mappát is.";
  }
  document.getElementById("successBox").style.display = "block";
  btn.textContent = "Elküldve ✓";
  try {
    await loadSessions();
    renderSessions();
  } catch (err) {
    console.error(err);
  }
}


/* ====================================================
   5/B. BÉRLET RENDELÉSE (berlet.html)
   A gombok csak akkor jelennek meg, ha a bérletfajta árulható az adatbázisban.
   ==================================================== */

let selectedPass = null;

async function initPasses() {
  const res = await fetch("api/berlet.php");
  if (!res.ok) throw new Error("Bérlet hiba: " + res.status);
  const types = await res.json();
  document.querySelectorAll("[data-credits]").forEach(slot => {
    const type = types.find(t => t.credits === Number(slot.dataset.credits));
    if (!type) return;
    const btn = document.createElement("button");
    btn.className = "berlet-btn";
    btn.textContent = "Megveszem →";
    btn.onclick = () => openPassModal(type);
    slot.replaceWith(btn);
  });
}

if (document.querySelector("[data-credits]")) initPasses().catch(err => console.error(err));

function openPassModal(type) {
  selectedPass = type;
  document.getElementById("passName").textContent = `${type.credits} alkalmas bérlet`;
  document.getElementById("passPrice").textContent = formatHUF(type.priceHuf);
  document.getElementById("passCash").checked = true;
  document.getElementById("passConsent").checked = false;
  document.getElementById("passSuccess").style.display = "none";
  const btn = document.getElementById("passSubmit");
  btn.disabled = false;
  btn.textContent = PASS_LABEL;
  document.getElementById("modalOverlay").classList.add("open");
  document.body.style.overflow = "hidden";
}

async function submitPass() {
  const value = id => document.getElementById(id).value.trim();
  if (!value("pName") || !value("pEmail")) {
    alert("Kérlek add meg a neved és email címed!");
    return;
  }
  if (!document.getElementById("passConsent").checked) {
    alert(BOOKING_ERRORS.no_consent);
    return;
  }
  const btn = document.getElementById("passSubmit");
  btn.disabled = true;
  btn.textContent = "Küldés...";
  let error = "server";
  let result = {};
  try {
    const res = await fetch("api/berlet.php", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        typeId: selectedPass.id, name: value("pName"), email: value("pEmail"), phone: value("pPhone"),
        consent: true,
        payment: document.getElementById("passCard").checked ? "card" : "cash",
      }),
    });
    result = await res.json();
    error = res.ok ? null : result.error;
  } catch (err) {
    console.error("Bérlet hiba:", err);
  }
  if (error) {
    btn.disabled = false;
    btn.textContent = PASS_LABEL;
    alert(BOOKING_ERRORS[error] || "Hiba történt. Kérlek próbáld újra!");
    return;
  }
  if (result.payUrl) {
    btn.textContent = "Tovább a fizetéshez...";
    location.href = result.payUrl;
    return;
  }
  btn.textContent = "Elküldve ✓";
  const box = document.getElementById("passSuccess");
  box.textContent = "✓ Köszönjük, megkaptuk a rendelésedet! A bérletet fizetés után használhatod."
    + (result.email ? " A részleteket emailben küldjük." : "");
  box.style.display = "block";
}


/* ====================================================
   6. NAVIGÁCIÓ
   ==================================================== */

function toggleMenu() {
  document.getElementById("navLinks").classList.toggle("open");
  document.querySelector(".nav-hamburger").classList.toggle("open");
}

document.addEventListener("click", e => {
  const nav = document.querySelector(".nav");
  if (nav && !nav.contains(e.target)) {
    const links = document.getElementById("navLinks");
    if (links) links.classList.remove("open");
  }
});

/* ====================================================
   NAV JAVÍTÁSOK
   1. Főoldal menüpont eltávolítása (ha régi szerverrel kerül elő)
   2. Rólam ne tűnjön el (overflow fix)
   3. "Foglalj helyet" gomb szöveg középre
   ==================================================== */
(function() {
  // 1. Főoldal eltávolítása
  document.querySelectorAll(".nav-links li").forEach(li => {
    if (li.textContent.trim() === "Főoldal") li.remove();
  });

  // 2 + 3. CSS fix injektálása
  const style = document.createElement("style");
  style.textContent = `
    .nav-links {
      overflow: visible !important;
    }
    .nav-inner {
      overflow: visible;
    }
    .nav-cta {
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
      line-height: 1 !important;
      text-align: center !important;
    }
  `;
  document.head.appendChild(style);
})();


/* ====================================================
   7. SCROLL REVEAL ANIMÁCIÓ
   ==================================================== */
(function() {
  const revealEls = document.querySelectorAll(
    '.section-header, .page-header, .hero-badge, .hero-desc, .hero-buttons, .hero-stats, .about-img-wrap, .about-label'
  );
  revealEls.forEach(el => el.classList.add('reveal'));

  const cardEls = document.querySelectorAll('.card, .loc-card, .session-row');
  cardEls.forEach((el, i) => {
    el.classList.add('reveal');
    el.style.transitionDelay = `${(i % 4) * 80}ms`;
  });

  const observer = new IntersectionObserver(entries => {
    entries.forEach(entry => {
      if (entry.isIntersecting) {
        entry.target.classList.add('visible');
        observer.unobserve(entry.target);
      }
    });
  }, { threshold: 0.08 });

  document.querySelectorAll('.reveal').forEach(el => observer.observe(el));
})();


/* ====================================================
   RÉGI, ELMENTETT OLDALAK FRISSÍTÉSE
   A böngésző a 2026. december 31. előtti oldalakat őrizheti. Az első friss
   oldal egyszer újra letölti a többit, hogy a menüből már az új nyíljon meg.
   ==================================================== */
window.addEventListener("load", async () => {
  // A próbaoldal és az élő oldal külön számít.
  const key = "frissitve " + new URL(".", location.href).pathname;
  try {
    if (localStorage.getItem(key) === "1") return;
    const pages = ["index", "helyszinek", "berlet", "online", "galeria", "rolam", "orarend", "aszf", "adatkezeles"]
      .map(name => name + ".html");
    const answers = await Promise.all(["./", ...pages].map(url => fetch(url, { cache: "reload" })));
    if (answers.every(res => res.ok)) localStorage.setItem(key, "1");
  } catch (err) { /* legközelebb újra próbálja */ }
});
