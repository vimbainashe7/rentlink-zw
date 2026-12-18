(async function () {
  const S = window.RentLinkStore;
  const esc = S.esc;
  const money = S.money;

  const auth = await S.requireRole("tenant", "../login.html");
  if (!auth) return;
  if (auth.denied) {
    document.getElementById("accessGuard").innerHTML = `
      <div class="access-denied">
        <span class="pill red">403 · ACCESS DENIED</span>
        <h2>Tenant Portal Restricted</h2>
        <p style="color:var(--muted);font-size:12.5px">You are signed in as <strong>${esc(auth.user.name)} (${esc(auth.user.role)})</strong>. Your role cannot access the Tenant Portal.</p>
        <a class="btn btn-primary" href="${S.getPortalPath(auth.user.role, false)}">Return to My Authorised Portal</a>
      </div>`;
    return;
  }

  let currentUser = auth.user;
  document.getElementById("portalShell").classList.remove("hidden");

  let activeSec = "dashboard";
  let findTab = "all";
  let aiIds = null;
  let aiMsg = "";
  let aiMatchMap = {};
  let activeThreadId = null;
  let favIdsSet = new Set();
  let map, markers = [];

  async function refreshUser() {
    const [me, favRes, enqRes, viewRes, appRes, notifRes] = await Promise.all([
      S.fetchSession(),
      S.api("/favourites"),
      S.api("/enquiries"),
      S.api("/viewings"),
      S.api("/applications"),
      S.api("/notifications")
    ]);
    if (me) currentUser = me;
    document.getElementById("topAvatar").src = currentUser.avatar;
    document.getElementById("topName").textContent = currentUser.name.split(" ")[0];

    favIdsSet = new Set(favRes.ok ? (favRes.favouriteIds || []) : []);
    const threads = enqRes.ok ? (enqRes.enquiries || []) : [];
    const views = (viewRes.ok ? (viewRes.viewings || []) : []).filter(v => v.status !== "Cancelled");
    const apps = appRes.ok ? (appRes.applications || []) : [];
    const unread = (notifRes.ok ? (notifRes.notifications || []) : []).filter(n => !n.read);

    document.getElementById("cntSaved").textContent = favIdsSet.size;
    document.getElementById("cntMsg").textContent = threads.length;
    document.getElementById("cntView").textContent = views.length;
    document.getElementById("cntApps").textContent = apps.length;
    document.getElementById("cntNotif").textContent = unread.length;
    document.getElementById("notifDot").style.display = unread.length ? "block" : "none";

    return { threads, views, apps, notifications: notifRes.ok ? notifRes.notifications : [] };
  }

  function renderPropertyCards(list, twoCol = true) {
    return `<div class="property-grid ${twoCol ? "" : "three-col"}">${list.map(p => {
      const isMH = p.organisationSlug === "mashonaland-holdings";
      const badge = isMH
        ? `<span class="pill dark">★ MH PORTFOLIO</span>`
        : (p.verificationStatus === "Verified"
          ? `<span class="pill green">✓ VERIFIED DIRECT</span>`
          : `<span class="pill amber">PENDING CHECK</span>`);
      const isSaved = favIdsSet.has(p.id);
      const matchInfo = aiMatchMap[p.id];
      const confBadge = p.confidence ? `<span class="util-tag">${p.confidence.verifiedChecksCount}/${p.confidence.totalChecksCount} checks</span>` : "";
      return `
        <article class="property-card">
          <div class="property-image">
            <img src="${esc(S.mediaUrl(p.images[0]))}" alt="${esc(p.title)}" loading="lazy">
            <div class="badge-stack">${badge}<span class="pill green">$0 Viewing Fee</span></div>
            <button class="heart-button ${isSaved ? "saved" : ""}" data-fav="${p.id}" type="button">${isSaved ? "♥" : "♡"}</button>
          </div>
          <div class="property-info">
            <div class="property-topline">
              <h3 class="property-title">${esc(p.title)}</h3>
              <div class="property-price">${money(p.price, p.currency)}<small>/mo</small></div>
            </div>
            <div class="property-location">⌖ ${esc(p.suburb)}, ${esc(p.city)} · ${esc(p.type)}</div>
            <div class="utility-row">${(p.amenities || []).slice(0, 2).map(a => `<span class="util-tag">${esc(a)}</span>`).join("")}${confBadge}</div>
            ${matchInfo && matchInfo.reasons.length ? `<div style="font-size:10.5px;color:var(--green);margin-bottom:4px">✓ ${esc(matchInfo.reasons.slice(0, 2).join(" · "))}</div>` : ""}
            ${matchInfo && matchInfo.missingInfo.length ? `<div style="font-size:10px;color:var(--amber);margin-bottom:4px">ℹ ${esc(matchInfo.missingInfo[0])}</div>` : ""}
            <div class="property-meta">
              <span>${p.category === "Commercial" || p.type === "Commercial" ? "Commercial unit" : `${p.beds} beds`}</span>
              <span>${p.baths} baths</span>
              <span>${p.areaSqm} m²</span>
            </div>
            <div class="property-footer">
              <div class="landlord"><img src="${esc(p.landlordAvatar)}" alt=""> ${esc(p.landlordName)}</div>
              <button class="view-details" data-inspect="${p.id}" type="button">Inspect &amp; Act ↗</button>
            </div>
          </div>
        </article>`;
    }).join("")}</div>`;
  }

  async function renderDashboard() {
    document.getElementById("tenantMain").innerHTML = `<div class="card"><p style="color:var(--muted)">Loading your dashboard...</p></div>`;
    const [state, propRes, histRes] = await Promise.all([
      refreshUser(),
      S.api("/properties?scope=public"),
      S.api("/search-history")
    ]);
    const avail = propRes.ok ? (propRes.properties || []) : [];
    const recs = avail.filter(p => p.verificationStatus === "Verified").slice(0, 3);
    const history = histRes.ok ? (histRes.history || []) : [];

    document.getElementById("tenantMain").innerHTML = `
      <section class="page-heading">
        <div>
          <div class="eyebrow"><span class="eyebrow-dot"></span> TENANT DASHBOARD</div>
          <h1>Welcome back, <span>${esc(currentUser.name.split(" ")[0])}</span></h1>
          <p>Browse verified properties directly from landlords &amp; Mashonaland Holdings with $0 viewing fees.</p>
        </div>
        <button class="btn btn-primary" id="dashFindBtn" type="button">⌕ Find Properties</button>
      </section>
      <div class="stats-grid">
        <div class="stat-card"><small>Saved Properties</small><strong>${favIdsSet.size}</strong><span>Shortlisted for comparison</span></div>
        <div class="stat-card"><small>Viewing Appointments</small><strong style="color:var(--green)">${state.views.length}</strong><span>$0 viewing fee guaranteed</span></div>
        <div class="stat-card"><small>Direct Enquiries</small><strong>${state.threads.length}</strong><span>No agents or brokers</span></div>
        <div class="stat-card"><small>Available Verified Units</small><strong>${avail.filter(p => p.verificationStatus === "Verified").length}</strong><span>Confirmed live listings</span></div>
      </div>
      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
          <h3 style="margin:0">Verified Properties Ready to Inspect</h3>
          <button class="btn-sm" id="dashAllBtn" type="button">View all listings ↗</button>
        </div>
        ${recs.length ? renderPropertyCards(recs, false) : `<div class="empty-state"><h3>No verified listings available</h3></div>`}
      </div>
      ${history.length ? `
        <div class="card">
          <h3>Recent Search History</h3>
          <div class="list-stack">
            ${history.slice(0, 5).map(h => `<div class="row-item"><span><strong>${esc(h.query_text || "Filtered search")}</strong> · ${h.results_count} result(s)</span><small style="color:var(--muted)">${esc(String(h.created_at).slice(0, 16))}</small></div>`).join("")}
          </div>
        </div>` : ""}
    `;
    document.getElementById("dashFindBtn").addEventListener("click", () => navigate("find"));
    document.getElementById("dashAllBtn").addEventListener("click", () => navigate("find"));
  }

  async function renderFind() {
    document.getElementById("tenantMain").innerHTML = `
      <section class="page-heading">
        <div>
          <div class="eyebrow"><span class="eyebrow-dot"></span> FIND PROPERTIES &amp; SMART MATCH</div>
          <h1>Find your next <span>verified rental.</span></h1>
          <p>Inspect photos, confidence checks, borehole/solar readiness, and move-in costs before scheduling a free viewing.</p>
        </div>
      </section>
      <section class="search-panel">
        <div class="search-tabs">
          <button class="search-tab ${findTab === "all" ? "active" : ""}" data-ftab="all" type="button">All Available</button>
          <button class="search-tab ${findTab === "verified" ? "active" : ""}" data-ftab="verified" type="button">Verified Only</button>
          <button class="search-tab ${findTab === "mh" ? "active" : ""}" data-ftab="mh" type="button">Mashonaland Holdings</button>
          <button class="search-tab ${findTab === "commercial" ? "active" : ""}" data-ftab="commercial" type="button">Commercial</button>
        </div>
        <div class="ai-search-row">
          <span class="ai-badge">✦ Smart Match</span>
          <input id="tenAiInput" type="text" placeholder="Describe what you need, e.g. '2 bed in Avondale under $450 with borehole'" />
          <button class="btn btn-primary" id="tenAiBtn" type="button" style="padding:7px 12px">Match</button>
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px">
          <button class="ai-chip" data-aprompt="2 bed in Avondale under $450 with borehole" type="button">2 bed Avondale &lt;$450 + borehole</button>
          <button class="ai-chip" data-aprompt="3 bed house with solar under $700" type="button">3 bed house + solar &lt;$700</button>
          <button class="ai-chip" data-aprompt="Commercial office or warehouse in Harare" type="button">Commercial / Warehouse</button>
        </div>
        <div class="search-controls">
          <div class="control-box"><small>LOCATION</small><input id="fLoc" value="Harare"></div>
          <div class="control-box"><small>TYPE</small><select id="fType"><option value="all">Any</option><option>Apartment</option><option>House</option><option>Townhouse</option><option>Commercial</option></select></div>
          <div class="control-box"><small>PRICE</small><select id="fPrice"><option value="all">Any</option><option value="0-400">$0 – $400</option><option value="401-700">$401 – $700</option><option value="701-2000">$701+</option></select></div>
          <div class="control-box" id="fBedsWrap"><small>BEDS</small><select id="fBeds"><option value="all">Any</option><option value="1">1+</option><option value="2">2+</option><option value="3">3+</option></select></div>
          <div class="control-box hidden" id="fSqmWrap"><small>MIN FLOOR AREA</small><select id="fSqm"><option value="">Any m²</option><option value="100">100+ m²</option><option value="200">200+ m²</option></select></div>
          <button class="btn btn-primary" id="fSearchBtn" type="button" style="height:46px">Search</button>
        </div>
        <div id="tenAiBanner" class="banner hidden" style="margin:12px 0 0"></div>
      </section>
      <div class="content-layout">
        <div id="findResults"></div>
        <aside class="map-panel">
          <div class="map-heading"><div><strong>Harare Map</strong><small>Click price pin to inspect</small></div></div>
          <div id="propertyMap"></div>
        </aside>
      </div>
    `;

    const toggleCategoryFilters = () => {
      const isComm = findTab === "commercial" || document.getElementById("fType").value === "Commercial";
      document.getElementById("fBedsWrap").classList.toggle("hidden", isComm);
      document.getElementById("fSqmWrap").classList.toggle("hidden", !isComm);
    };

    const apply = async () => {
      toggleCategoryFilters();
      document.getElementById("findResults").innerHTML = `<div class="card"><p style="color:var(--muted)">Searching live listings...</p></div>`;
      const qs = new URLSearchParams({ scope: "public" });
      if (findTab !== "all") qs.set("tab", findTab);
      const loc = document.getElementById("fLoc").value.trim();
      const type = document.getElementById("fType").value;
      const price = document.getElementById("fPrice").value;
      const beds = document.getElementById("fBeds").value;
      const sqm = document.getElementById("fSqm").value;

      if (loc) qs.set("location", loc);
      if (type !== "all") qs.set("type", type);
      if (price === "0-400") { qs.set("minPrice", "0"); qs.set("maxPrice", "400"); }
      else if (price === "401-700") { qs.set("minPrice", "401"); qs.set("maxPrice", "700"); }
      else if (price === "701-2000") { qs.set("minPrice", "701"); }
      if (!document.getElementById("fBedsWrap").classList.contains("hidden") && beds !== "all") qs.set("minBeds", beds);
      if (!document.getElementById("fSqmWrap").classList.contains("hidden") && sqm) qs.set("minSqm", sqm);

      const res = await S.api("/properties?" + qs.toString());
      let list = res.ok ? (res.properties || []) : [];
      if (aiIds) list = list.filter(p => aiIds.includes(p.id));

      document.getElementById("findResults").innerHTML = list.length
        ? renderPropertyCards(list, true)
        : `<div class="empty-state"><h3>No matching rentals</h3><p style="color:var(--muted)">Try clearing Smart Match or price filters.</p></div>`;

      const b = document.getElementById("tenAiBanner");
      if (aiIds) {
        b.innerHTML = `<span>✦ <strong>Smart Match:</strong> ${esc(aiMsg)}</span><button class="btn-sm" id="clrAi" type="button">Clear</button>`;
        b.classList.remove("hidden");
        document.getElementById("clrAi").addEventListener("click", () => { aiIds = null; aiMsg = ""; aiMatchMap = {}; apply(); });
      } else b.classList.add("hidden");

      if (map) {
        markers.forEach(m => map.removeLayer(m));
        markers = [];
        list.forEach(p => {
          if (!p.coords || p.coords.length !== 2) return;
          const m = L.marker(p.coords, {
            icon: L.divIcon({ className: "", html: `<div class="price-marker">${money(p.price, p.currency)}</div>`, iconSize: [72, 28], iconAnchor: [36, 28] })
          }).addTo(map);
          m.bindPopup(`<strong>${esc(p.title)}</strong><br>${esc(p.suburb)}<br><b>${money(p.price, p.currency)}/mo</b>`);
          markers.push(m);
        });
      }
    };

    if (window.L) {
      map = L.map("propertyMap", { scrollWheelZoom: false }).setView([-17.805, 31.062], 12);
      L.tileLayer("https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}", {
        attribution: "Tiles &copy; Esri &mdash; Source: Esri, HERE, Garmin, OpenStreetMap contributors",
        maxZoom: 19
      }).addTo(map);
      setTimeout(() => map && map.invalidateSize(), 150);
    }

    document.querySelectorAll("[data-ftab]").forEach(btn => btn.addEventListener("click", () => {
      document.querySelectorAll("[data-ftab]").forEach(x => x.classList.remove("active"));
      btn.classList.add("active");
      findTab = btn.dataset.ftab;
      apply();
    }));
    document.getElementById("fType").addEventListener("change", toggleCategoryFilters);
    document.getElementById("fSearchBtn").addEventListener("click", apply);
    const runMatch = async q => {
      const res = await S.api("/ai/match", { method: "POST", body: { query: q } });
      if (!res.ok) return S.showToast(res.error || "Matching failed.");
      aiIds = res.ids || [];
      aiMsg = res.explanation || "";
      aiMatchMap = {};
      (res.matches || []).forEach(m => { aiMatchMap[m.propertyId] = m; });
      apply();
    };
    document.getElementById("tenAiBtn").addEventListener("click", () => runMatch(document.getElementById("tenAiInput").value));
    document.querySelectorAll("[data-aprompt]").forEach(c => c.addEventListener("click", () => {
      document.getElementById("tenAiInput").value = c.dataset.aprompt;
      runMatch(c.dataset.aprompt);
    }));
    apply();
  }

  async function renderSaved() {
    const res = await S.api("/favourites");
    const list = res.ok ? (res.properties || []) : [];
    favIdsSet = new Set(list.map(p => p.id));
    const avg = list.length ? Math.round(list.reduce((s, p) => s + p.price, 0) / list.length) : 0;
    document.getElementById("tenantMain").innerHTML = `
      <section class="page-heading">
        <div>
          <div class="eyebrow"><span class="eyebrow-dot"></span> SAVED SHORTLIST</div>
          <h1>Saved <span>Properties</span></h1>
          <p>Compare verified options side by side before requesting a free viewing.</p>
        </div>
      </section>
      ${list.length ? `<div class="banner"><span>✦ <strong>Illustrative Fee Savings:</strong> Comparing ${list.length} listings online avoids unnecessary paid trips (illustrative estimate ~<b>${money(list.length * 25 + Math.round(avg * 0.3))}</b>).</span></div>` : ""}
      ${list.length ? renderPropertyCards(list, false) : `<div class="empty-state"><h3>No saved properties yet</h3><button class="btn btn-primary" id="goFindBtn" type="button">Browse Rentals</button></div>`}
    `;
    if (document.getElementById("goFindBtn")) document.getElementById("goFindBtn").addEventListener("click", () => navigate("find"));
  }

  async function renderMessages() {
    const res = await S.api("/enquiries");
    const threads = res.ok ? (res.enquiries || []) : [];
    if (!activeThreadId && threads.length) activeThreadId = threads[0].id;
    const active = threads.find(t => t.id === activeThreadId) || threads[0];

    document.getElementById("tenantMain").innerHTML = `
      <section class="page-heading">
        <div>
          <div class="eyebrow"><span class="eyebrow-dot"></span> DIRECT LANDLORD COMMUNICATION</div>
          <h1>Direct <span>Messages</span></h1>
          <p>Private, database-recorded enquiry threads with property owners and authorised representatives.</p>
        </div>
      </section>
      <div class="banner"><span>🛡 <strong>$0 Viewing Fee Guarantee:</strong> Never pay cash or EcoCash before signing an official lease. Report any fee demand immediately.</span></div>
      <div class="messages-layout">
        <div class="thread-list">
          ${threads.length ? threads.map(t => `
            <button type="button" class="thread-item ${active && active.id === t.id ? "active" : ""}" data-thread="${t.id}">
              <img src="${esc(t.landlordAvatar)}" alt="">
              <div style="min-width:0">
                <strong style="font-size:12px">${esc(t.landlordName)}</strong>
                <small style="display:block;font-size:10px;color:var(--muted)">${esc(t.propertyTitle)} · ${esc(t.referenceCode)}</small>
              </div>
            </button>`).join("") : `<div style="padding:20px;color:var(--muted);font-size:12px">No enquiries yet.</div>`}
        </div>
        <div class="chat-panel">
          ${active ? `
            <div class="chat-header">
              <div>
                <strong>${esc(active.landlordName)}</strong> <span class="pill blue">${esc(active.status)}</span><br>
                <small style="color:var(--muted)">${esc(active.propertyTitle)} · ${money(active.propertyPrice)}/mo · Ref: ${esc(active.referenceCode)}</small>
              </div>
              <button class="btn-sm primary" data-book-prop="${active.propertyId}" type="button">Request Free Viewing</button>
            </div>
            <div class="chat-messages" id="chatMsgs">
              ${active.items.map(m => `
                <div class="chat-bubble ${m.senderId === currentUser.id ? "me" : "them"}">
                  ${esc(m.text)}
                  <span>${esc(m.time)}</span>
                </div>`).join("")}
            </div>
            <form class="chat-compose" id="tenChatForm">
              <input id="tenChatInput" placeholder="Write directly to landlord..." required>
              <button class="btn btn-primary" type="submit">Send</button>
            </form>` : `<div style="padding:40px;text-align:center;color:var(--muted)">Inspect any property and click "Message Landlord".</div>`}
        </div>
      </div>
    `;

    const box = document.getElementById("chatMsgs");
    if (box) box.scrollTop = box.scrollHeight;
    document.querySelectorAll("[data-thread]").forEach(b => b.addEventListener("click", () => {
      activeThreadId = Number(b.dataset.thread);
      renderMessages();
    }));
    if (document.getElementById("tenChatForm")) {
      document.getElementById("tenChatForm").addEventListener("submit", async e => {
        e.preventDefault();
        const txt = document.getElementById("tenChatInput").value.trim();
        if (!txt) return;
        const sendRes = await S.api(`/enquiries/${active.id}/messages`, { method: "POST", body: { text: txt } });
        if (!sendRes.ok) return S.showToast(sendRes.error || "Could not send message.");
        await refreshUser();
        renderMessages();
      });
    }
  }

  async function renderViewings() {
    const res = await S.api("/viewings");
    const list = res.ok ? (res.viewings || []) : [];
    document.getElementById("tenantMain").innerHTML = `
      <section class="page-heading">
        <div>
          <div class="eyebrow"><span class="eyebrow-dot"></span> VIEWING APPOINTMENTS</div>
          <h1>My Viewing <span>Appointments</span></h1>
          <p>Track requested, confirmed, rescheduled, completed, and cancelled direct viewings.</p>
        </div>
        <button class="btn btn-primary" id="vFindBtn" type="button">Request New Viewing</button>
      </section>
      <div class="list-stack">
        ${list.length ? list.map(v => {
          const cls = v.status === "Confirmed" || v.status === "Completed" ? "green" : (v.status === "Cancelled" || v.status === "Rejected" || v.status === "No-show" ? "red" : "amber");
          return `
            <div class="row-item">
              <div class="row-main">
                <img src="${esc(S.mediaUrl(v.propertyImage))}" alt="">
                <div>
                  <strong>${esc(v.propertyTitle)}</strong> · <span class="pill ${cls}">${esc(v.status)}</span>
                  <div style="font-size:11px;color:var(--muted);margin-top:2px">📅 ${esc(v.date)} at ${esc(v.time)} · Representative: ${esc(v.landlordName)} · <b>$0 Fee</b></div>
                  <div style="font-size:11px;color:#4f6058;margin-top:2px">${esc(v.notes)}</div>
                  ${v.rejectionReason ? `<div style="font-size:10.5px;color:var(--red);margin-top:2px">Note: ${esc(v.rejectionReason)}</div>` : ""}
                </div>
              </div>
              <div style="display:flex;gap:6px">
                ${!["Cancelled", "Rejected", "Completed", "No-show"].includes(v.status) ? `<button class="btn-sm danger" data-cancel-view="${v.id}" type="button">Cancel</button>` : ""}
                <button class="btn-sm" data-inspect="${v.propertyId}" type="button">Inspect</button>
              </div>
            </div>`;
        }).join("") : `<div class="empty-state"><h3>No appointments scheduled</h3></div>`}
      </div>
    `;
    document.getElementById("vFindBtn").addEventListener("click", () => navigate("find"));
  }

  async function renderApplications() {
    const res = await S.api("/applications");
    const list = res.ok ? (res.applications || []) : [];
    document.getElementById("tenantMain").innerHTML = `
      <section class="page-heading">
        <div>
          <div class="eyebrow"><span class="eyebrow-dot"></span> MY APPLICATIONS</div>
          <h1>Rental <span>Applications</span></h1>
          <p>Applications submitted directly to landlords using your Tenant Readiness Passport.</p>
        </div>
      </section>
      <div class="list-stack">
        ${list.length ? list.map(a => {
          const cls = a.status === "Approved" ? "green" : (a.status === "Declined" ? "red" : "amber");
          return `
            <div class="row-item">
              <div>
                <strong>${esc(a.propertyTitle)}</strong> · <span class="pill ${cls}">${esc(a.status)}</span>
                <div style="font-size:11px;color:var(--muted);margin-top:3px">Move-in: ${esc(a.moveInDate)} · Income: ${esc(a.incomeBracket)} · Submitted: ${esc(a.createdAt)}</div>
                <div style="font-size:11px;margin-top:3px">${esc(a.notes)}</div>
              </div>
              <button class="btn-sm" data-inspect="${a.propertyId}" type="button">View Property</button>
            </div>`;
        }).join("") : `<div class="empty-state"><h3>No applications submitted yet</h3><p style="color:var(--muted)">Inspect a property and click "Submit Application".</p></div>`}
      </div>
    `;
  }

  async function renderNotifications() {
    const res = await S.api("/notifications");
    const list = res.ok ? (res.notifications || []) : [];
    await S.api("/notifications/read-all", { method: "POST" });
    await refreshUser();
    document.getElementById("tenantMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> ACTIVITY</div><h1>Notifications</h1></div></section>
      <div class="list-stack">
        ${list.length ? list.map(n => `<div class="row-item"><span>${esc(n.text)}</span><small style="color:var(--muted)">${esc(n.time)}</small></div>`).join("") : `<div class="empty-state"><h3>All caught up</h3></div>`}
      </div>
    `;
  }

  function renderProfile() {
    const p = currentUser.profile || {};
    document.getElementById("tenantMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> MY PROFILE &amp; PASSPORT</div><h1>Tenant <span>Profile &amp; Passport</span></h1><p>Keep your contact and pre-qualification details current for faster lease approvals.</p></div></section>
      <div class="card">
        <form id="tenProfileForm" class="form-grid">
          <div class="field"><label>FULL NAME</label><input id="tpName" value="${esc(currentUser.name)}" required></div>
          <div class="field"><label>PHONE NUMBER</label><input id="tpPhone" value="${esc(currentUser.phone)}" required></div>
          <div class="field"><label>OCCUPATION</label><input id="tpOcc" value="${esc(p.occupation || "")}"></div>
          <div class="field"><label>MONTHLY INCOME BRACKET</label><input id="tpInc" value="${esc(p.incomeBracket || "")}"></div>
          <div class="field"><label>HOUSEHOLD SIZE</label><input id="tpHouse" value="${esc(p.householdSize || "")}"></div>
          <div class="field"><label>TARGET MOVE-IN DATE</label><input id="tpDate" type="date" value="${esc(p.moveInDate || "2027-01-01")}"></div>
          <div class="field full"><label>PREFERRED SUBURBS</label><input id="tpSub" value="${esc(p.preferredSuburbs || "")}"></div>
          <div class="field full"><button class="btn btn-primary" type="submit">Save Profile &amp; Passport</button></div>
        </form>
      </div>
    `;
    document.getElementById("tenProfileForm").addEventListener("submit", async e => {
      e.preventDefault();
      const res = await S.api("/auth/profile", {
        method: "PUT",
        body: {
          name: document.getElementById("tpName").value.trim(),
          phone: document.getElementById("tpPhone").value.trim(),
          profile: {
            occupation: document.getElementById("tpOcc").value.trim(),
            incomeBracket: document.getElementById("tpInc").value.trim(),
            householdSize: document.getElementById("tpHouse").value.trim(),
            moveInDate: document.getElementById("tpDate").value,
            preferredSuburbs: document.getElementById("tpSub").value.trim()
          }
        }
      });
      if (!res.ok) return S.showToast(res.error || "Update failed.");
      currentUser = res.user;
      await refreshUser();
      S.showToast("Tenant profile & passport updated.");
    });
  }

  function renderSettings() {
    document.getElementById("tenantMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> SECURITY &amp; PRIVACY</div><h1>Account <span>Settings</span></h1></div></section>
      <div class="card">
        <h3>Change Password</h3>
        <form id="pwForm" class="form-grid">
          <div class="field"><label>NEW PASSWORD</label><input id="newPw" type="password" minlength="6" required></div>
          <div class="field"><label>CONFIRM PASSWORD</label><input id="confPw" type="password" minlength="6" required></div>
          <div class="field full"><button class="btn btn-primary" type="submit">Update Password</button></div>
        </form>
      </div>
      <div class="card">
        <h3>Privacy &amp; Data Protection (ZW CDPA)</h3>
        <p style="font-size:12px;color:var(--muted)">Your account is strictly scoped to <strong>Tenant</strong> permissions enforced server-side. Personal data is handled in line with Zimbabwe's Cyber and Data Protection Act [Chapter 12:07].</p>
        <button class="btn btn-danger" id="delReqBtn" type="button">Request Account Deletion</button>
      </div>
    `;
    document.getElementById("pwForm").addEventListener("submit", async e => {
      e.preventDefault();
      const a = document.getElementById("newPw").value;
      const b = document.getElementById("confPw").value;
      if (a !== b) return S.showToast("Passwords do not match.");
      const res = await S.api("/auth/password", { method: "PUT", body: { newPassword: a, confirmPassword: b } });
      if (!res.ok) return S.showToast(res.error || "Failed to update password.");
      e.target.reset();
      S.showToast("Password updated.");
    });
    document.getElementById("delReqBtn").addEventListener("click", async () => {
      const res = await S.api("/reports", { method: "POST", body: { category: "Privacy / Account Deletion Request", details: "Tenant requested account deletion under ZW CDPA." } });
      S.showToast(res.ok ? "Account deletion request logged with Administrators." : (res.error || "Could not submit request."));
    });
  }

  function renderSupport() {
    document.getElementById("tenantMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> HELP &amp; SUPPORT</div><h1>Help &amp; <span>Anti-Fraud Support</span></h1></div></section>
      <div class="card">
        <h3>Frequently Asked Questions</h3>
        <p style="font-size:12px;line-height:1.6"><strong>Do I ever pay a viewing fee?</strong> No. Viewing fees on RentLink ZW are strictly $0. Report any listing demanding a fee.<br><strong>How do I know a property is genuine?</strong> Inspect the 6-dimension RentLink Property Confidence Profile on every listing before travelling.</p>
      </div>
      <div class="card">
        <h3>Share Tenant Pilot Feedback</h3>
        <p style="font-size:12px;color:var(--muted);margin-top:0">Help us measure discovery speed, listing accuracy, and unnecessary trips avoided.</p>
        <form id="tenFbForm" class="form-grid">
          <div class="field"><label>SATISFACTION RATING (1–5)</label><select id="fbRating"><option value="5">5 — Very Satisfied</option><option value="4">4 — Satisfied</option><option value="3">3 — Neutral</option><option value="2">2 — Dissatisfied</option><option value="1">1 — Very Dissatisfied</option></select></div>
          <div class="field"><label>UNNECESSARY VIEWINGS AVOIDED</label><input id="fbAvoided" type="number" min="0" max="20" value="2"></div>
          <div class="field full"><label>COMMENTS</label><textarea id="fbComments" rows="2" placeholder="Did online photos, utilities & confidence checks help you decide before travelling?"></textarea></div>
          <div class="field full"><button class="btn btn-primary" type="submit">Submit Feedback</button></div>
        </form>
      </div>
      <div class="card">
        <h3>Submit a Support / Fraud Report</h3>
        <form id="supForm">
          <div class="field"><label>DETAILS</label><textarea id="supTxt" rows="3" placeholder="Describe any issue or suspicious viewing fee request..." required></textarea></div>
          <button class="btn btn-primary" type="submit">Send to Admin Support</button>
        </form>
      </div>
    `;
    document.getElementById("tenFbForm").addEventListener("submit", async e => {
      e.preventDefault();
      const res = await S.api("/feedback", {
        method: "POST",
        body: {
          rating: Number(document.getElementById("fbRating").value),
          listingAccurate: true,
          avoidedUnnecessaryTrips: Number(document.getElementById("fbAvoided").value) || 0,
          comments: document.getElementById("fbComments").value.trim()
        }
      });
      if (!res.ok) return S.showToast(res.error || "Could not submit feedback.");
      e.target.reset();
      S.showToast("Thank you! Tenant feedback recorded.");
    });
    document.getElementById("supForm").addEventListener("submit", async e => {
      e.preventDefault();
      const res = await S.api("/reports", {
        method: "POST",
        body: { category: "Tenant Support / Dispute", details: document.getElementById("supTxt").value.trim() }
      });
      if (!res.ok) return S.showToast(res.error || "Could not submit report.");
      e.target.reset();
      S.showToast("Report sent to Administrators.");
    });
  }

  function openModal(html) {
    document.getElementById("tenantModalBody").innerHTML = html;
    document.getElementById("tenantModal").classList.remove("hidden");
  }
  function closeModal() { document.getElementById("tenantModal").classList.add("hidden"); }

  async function inspectProperty(id) {
    const res = await S.api(`/properties/${id}`);
    if (!res.ok || !res.property) return S.showToast(res.error || "Could not load property.");
    const p = res.property;
    const savedFee = 50 + Math.round(p.price * 0.3);
    openModal(`
      <span class="eyebrow"><span class="eyebrow-dot"></span> ${p.verificationStatus === "Verified" ? "ADMIN VERIFIED LISTING" : "UNVERIFIED — PENDING ADMIN CHECK"}</span>
      <h2 style="margin:6px 0">${esc(p.title)}</h2>
      <p style="margin:0;color:var(--muted);font-size:12px">⌖ ${esc(p.address)} · Representative: <strong>${esc(p.landlordName)}</strong></p>
      <img class="modal-hero" id="tenHero" src="${esc(S.mediaUrl(p.images[0]))}" alt="">
      <div class="thumb-row" id="tenThumbs">${p.images.map((s, i) => `<img src="${esc(S.mediaUrl(s))}" data-tidx="${i}" class="${i === 0 ? "active" : ""}">`).join("")}</div>
      <p style="font-size:12px;line-height:1.55">${esc(p.description)}</p>
      ${p.virtualTourUrl ? `<div class="banner"><span>🎥 Virtual Walkthrough Ready</span><span style="font-weight:700">${esc(p.virtualTourUrl)}</span></div>` : ""}
      <div class="modal-cards">
        <div class="mini-box">
          <h4>Utility Scorecard</h4>
          <div class="cost-row"><span>Water:</span><strong>${esc(p.water || "Not specified")}</strong></div>
          <div class="cost-row"><span>Power:</span><strong>${esc(p.power || "Not specified")}</strong></div>
          <div class="cost-row"><span>Security:</span><strong>${esc(p.security || "Not specified")}</strong></div>
          <div class="cost-row"><span>Viewing Hours:</span><strong>${esc(p.viewingAvailability || "By appointment")}</strong></div>
        </div>
        <div class="mini-box">
          <h4>Move-In Costs</h4>
          <div class="cost-row"><span>Monthly Rent:</span><strong>${money(p.price, p.currency)}</strong></div>
          <div class="cost-row"><span>Deposit:</span><strong>${money(p.deposit, p.currency)}</strong></div>
          <div class="cost-row"><span>Viewing Fee:</span><strong style="color:var(--green)">$0</strong></div>
          <div class="cost-row saved"><span>Saved vs. Broker:</span><strong>~${money(savedFee, p.currency)}</strong></div>
        </div>
      </div>
      ${S.renderConfidenceBlock(p)}
      <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">
        <button class="btn btn-primary" id="mBookBtn" type="button">Request Free Viewing ($0)</button>
        <button class="btn btn-soft" id="mMsgBtn" type="button">Message Landlord</button>
        <button class="btn" id="mApplyBtn" type="button">Submit Application</button>
        <button class="btn btn-danger" id="mRepBtn" type="button">Report Listing</button>
      </div>
    `);

    document.getElementById("tenThumbs").addEventListener("click", e => {
      const img = e.target.closest("[data-tidx]");
      if (!img) return;
      document.getElementById("tenHero").src = S.mediaUrl(p.images[Number(img.dataset.tidx)]);
      document.querySelectorAll("#tenThumbs img").forEach(x => x.classList.remove("active"));
      img.classList.add("active");
    });

    document.getElementById("mMsgBtn").addEventListener("click", async () => {
      const enqRes = await S.api("/enquiries", { method: "POST", body: { propertyId: p.id } });
      if (!enqRes.ok) return S.showToast(enqRes.error || "Could not start enquiry.");
      activeThreadId = enqRes.id;
      closeModal();
      await refreshUser();
      navigate("messages");
    });

    document.getElementById("mBookBtn").addEventListener("click", () => openBookingForm(p));

    document.getElementById("mApplyBtn").addEventListener("click", async () => {
      const appRes = await S.api("/applications", { method: "POST", body: { propertyId: p.id } });
      if (!appRes.ok) return S.showToast(appRes.error || "Could not submit application.");
      closeModal();
      await refreshUser();
      S.showToast("Rental application submitted directly to landlord!");
      navigate("applications");
    });

    document.getElementById("mRepBtn").addEventListener("click", async () => {
      const repRes = await S.api("/reports", {
        method: "POST",
        body: { propertyId: p.id, category: "Suspicious Listing / Fee Demand", details: `Reported by ${currentUser.name} on ${p.title}.` }
      });
      if (!repRes.ok) return S.showToast(repRes.error || "Could not report listing.");
      closeModal();
      S.showToast("Listing reported to Admin moderation queue.");
    });
  }

  function openBookingForm(p) {
    openModal(`
      <span class="eyebrow"><span class="eyebrow-dot"></span> FREE VIEWING REQUEST</span>
      <h2 style="margin:6px 0">Book Viewing: ${esc(p.title)}</h2>
      <p style="font-size:12px;color:var(--muted)">Viewing fee: <strong style="color:var(--green)">$0.00</strong> · Available: ${esc(p.viewingAvailability || "By appointment")}</p>
      <form id="tenBookForm" class="form-grid">
        <div class="field"><label>DATE</label><input id="vbDate" type="date" value="2026-12-22" required></div>
        <div class="field"><label>TIME</label><select id="vbTime"><option>09:30</option><option>11:00</option><option>14:30</option><option>16:00</option></select></div>
        <div class="field full"><label>NOTE TO LANDLORD</label><textarea id="vbNote" rows="2">Requesting direct $0-fee viewing.</textarea></div>
        <div class="field full"><button class="btn btn-primary" type="submit">Send Viewing Request</button></div>
      </form>
    `);
    document.getElementById("tenBookForm").addEventListener("submit", async e => {
      e.preventDefault();
      const res = await S.api("/viewings", {
        method: "POST",
        body: {
          propertyId: p.id,
          date: document.getElementById("vbDate").value,
          time: document.getElementById("vbTime").value,
          notes: document.getElementById("vbNote").value.trim()
        }
      });
      if (!res.ok) return S.showToast(res.error || "Could not request viewing.");
      closeModal();
      await refreshUser();
      S.showToast("Viewing requested!");
      navigate("viewings");
    });
  }

  function navigate(sec) {
    activeSec = sec;
    document.querySelectorAll("[data-sec]").forEach(b => b.classList.toggle("active", b.dataset.sec === sec));
    const sb = document.getElementById("sidebar");
    if (sb) sb.classList.remove("open");
    const titles = {
      dashboard: "Dashboard",
      find: "Find Properties",
      saved: "Saved Properties",
      messages: "Direct Messages",
      viewings: "Viewing Appointments",
      applications: "My Applications",
      notifications: "Notifications",
      profile: "My Profile & Passport",
      settings: "Settings",
      support: "Help & Support"
    };
    document.getElementById("crumbText").textContent = titles[sec] || sec;
    map = null;
    if (sec === "dashboard") renderDashboard();
    else if (sec === "find") renderFind();
    else if (sec === "saved") renderSaved();
    else if (sec === "messages") renderMessages();
    else if (sec === "viewings") renderViewings();
    else if (sec === "applications") renderApplications();
    else if (sec === "notifications") renderNotifications();
    else if (sec === "profile") renderProfile();
    else if (sec === "settings") renderSettings();
    else if (sec === "support") renderSupport();
  }

  document.querySelectorAll("[data-sec]").forEach(btn => btn.addEventListener("click", () => navigate(btn.dataset.sec)));
  document.getElementById("topNotifBtn").addEventListener("click", () => navigate("notifications"));
  const mobBtn = document.getElementById("mobileMenu");
  if (mobBtn) mobBtn.addEventListener("click", () => document.getElementById("sidebar")?.classList.toggle("open"));
  document.getElementById("logoutBtn").addEventListener("click", () => S.logout("../index.html"));
  document.getElementById("tenantModalClose").addEventListener("click", closeModal);
  document.getElementById("tenantModal").addEventListener("click", e => { if (e.target.id === "tenantModal") closeModal(); });

  document.getElementById("tenantMain").addEventListener("click", async e => {
    const fav = e.target.closest("[data-fav]");
    if (fav) {
      const pid = Number(fav.dataset.fav);
      const res = await S.api(`/favourites/${pid}`, { method: "POST" });
      if (!res.ok) return S.showToast(res.error || "Could not update saved list.");
      await refreshUser();
      navigate(activeSec);
      S.showToast(res.saved ? "Property saved." : "Removed from saved.");
      return;
    }
    const ins = e.target.closest("[data-inspect]");
    if (ins) { inspectProperty(Number(ins.dataset.inspect)); return; }

    const bk = e.target.closest("[data-book-prop]");
    if (bk) {
      const res = await S.api(`/properties/${Number(bk.dataset.bookProp)}?recordView=0`);
      if (res.ok && res.property) openBookingForm(res.property);
      return;
    }

    const cancelV = e.target.closest("[data-cancel-view]");
    if (cancelV) {
      const res = await S.api(`/viewings/${Number(cancelV.dataset.cancelView)}`, { method: "PUT", body: { status: "Cancelled" } });
      if (!res.ok) return S.showToast(res.error || "Could not cancel viewing.");
      await refreshUser();
      renderViewings();
      S.showToast("Viewing cancelled.");
    }
  });

  await refreshUser();
  navigate("dashboard");
})();
