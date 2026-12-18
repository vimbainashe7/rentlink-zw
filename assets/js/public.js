(function () {
  const S = window.RentLinkStore;
  const esc = S.esc;
  const money = S.money;

  let activeTab = "all";
  let aiIds = null;
  let aiText = "";
  let aiMatchMap = {};
  let currentList = [];
  let map, markers = [];

  async function renderTopNav() {
    const user = await S.fetchSession();
    const wrap = document.getElementById("pubNavActions");
    if (user) {
      wrap.innerHTML = `
        <a class="btn btn-primary" href="${S.getPortalPath(user.role, true)}">Open My Portal ↗</a>
        <button class="btn" id="pubLogoutBtn" type="button">Sign Out</button>
      `;
      document.getElementById("pubLogoutBtn").addEventListener("click", async () => {
        await S.logout();
        await renderTopNav();
        S.showToast("Signed out.");
      });
    } else {
      wrap.innerHTML = `
        <a class="btn" href="login.html">Sign In</a>
        <a class="btn btn-primary" href="login.html?mode=register">Get Started</a>
      `;
    }
  }

  async function fetchPublishedListings() {
    const qs = new URLSearchParams({ scope: "public" });
    if (activeTab !== "all") qs.set("tab", activeTab);

    const loc = document.getElementById("pubLoc").value.trim();
    const type = document.getElementById("pubType").value;
    const price = document.getElementById("pubPrice").value;
    const beds = document.getElementById("pubBeds").value;

    if (loc) qs.set("location", loc);
    if (type !== "all") qs.set("type", type);
    if (beds !== "all") qs.set("minBeds", beds);
    if (price === "0-400") { qs.set("minPrice", "0"); qs.set("maxPrice", "400"); }
    else if (price === "401-700") { qs.set("minPrice", "401"); qs.set("maxPrice", "700"); }
    else if (price === "701-2000") { qs.set("minPrice", "701"); }

    const res = await S.api("/properties?" + qs.toString());
    if (!res.ok) {
      S.showToast(res.error || "Could not load properties.");
      return [];
    }
    let list = res.properties || [];
    if (aiIds) {
      list = list.filter(p => aiIds.includes(p.id));
    }
    return list;
  }

  async function renderListings() {
    const grid = document.getElementById("pubGrid");
    grid.innerHTML = `<div style="padding:20px;color:var(--muted);font-size:12.5px">Loading verified listings...</div>`;

    const list = await fetchPublishedListings();
    currentList = list;
    document.getElementById("pubCount").textContent = list.length;
    document.getElementById("pubEmpty").classList.toggle("hidden", list.length > 0);
    grid.classList.toggle("hidden", list.length === 0);

    grid.innerHTML = list.map(p => {
      const isMH = p.organisationSlug === "mashonaland-holdings";
      const badge = isMH
        ? `<span class="pill dark">★ MH PORTFOLIO</span>`
        : (p.verificationStatus === "Verified"
          ? `<span class="pill green">✓ VERIFIED DIRECT</span>`
          : `<span class="pill amber">PENDING CHECK</span>`);
      const utils = (p.amenities || []).slice(0, 3).map(a => `<span class="util-tag">${esc(a)}</span>`).join("");
      const matchInfo = aiMatchMap[p.id];

      return `
        <article class="property-card">
          <div class="property-image">
            <img src="${esc(S.mediaUrl(p.images[0]))}" alt="${esc(p.title)}" loading="lazy" onerror="this.src='https://images.unsplash.com/photo-1600585154340-be6161a56a0c?w=900&auto=format&fit=crop'">
            <div class="badge-stack">${badge}<span class="pill green">$0 Viewing Fee</span></div>
          </div>
          <div class="property-info">
            <div class="property-topline">
              <h3 class="property-title">${esc(p.title)}</h3>
              <div class="property-price">${money(p.price, p.currency)}<small>/mo</small></div>
            </div>
            <div class="property-location">⌖ ${esc(p.suburb)}, ${esc(p.city)} · ${esc(p.type)}</div>
            <div class="utility-row">${utils}</div>
            ${matchInfo && matchInfo.reasons.length ? `<div style="font-size:10.5px;color:var(--green);margin-bottom:6px">✓ ${esc(matchInfo.reasons.slice(0, 2).join(" · "))}</div>` : ""}
            <div class="property-meta">
              <span>${p.category === "Commercial" || p.type === "Commercial" ? "Commercial unit" : `${p.beds} beds`}</span>
              <span>${p.baths} baths</span>
              <span>${p.areaSqm} m²</span>
            </div>
            <div class="property-footer">
              <div class="landlord"><img src="${esc(p.landlordAvatar)}" alt=""> ${esc(p.landlordName)}</div>
              <button class="view-details" data-pub-detail="${p.id}" type="button">Inspect details ↗</button>
            </div>
          </div>
        </article>`;
    }).join("");

    const banner = document.getElementById("pubAiBanner");
    if (aiIds) {
      banner.innerHTML = `<span>✦ <strong>Smart Match:</strong> ${esc(aiText)}</span><button class="btn-sm" id="pubClearAi" type="button">Clear</button>`;
      banner.classList.remove("hidden");
      document.getElementById("pubClearAi").addEventListener("click", () => {
        aiIds = null; aiText = ""; aiMatchMap = {}; document.getElementById("pubAiInput").value = ""; renderListings();
      });
    } else {
      banner.classList.add("hidden");
    }

    updateMapMarkers(list);
  }

  function updateMapMarkers(list) {
    if (!map) return;
    markers.forEach(m => map.removeLayer(m));
    markers = [];
    list.forEach(p => {
      if (!p.coords || p.coords.length !== 2) return;
      const m = L.marker(p.coords, {
        icon: L.divIcon({ className: "", html: `<div class="price-marker">${money(p.price, p.currency)}</div>`, iconSize: [72, 28], iconAnchor: [36, 28] })
      }).addTo(map);
      m.bindPopup(`<strong>${esc(p.title)}</strong><br>${esc(p.suburb)}<br><b>${money(p.price, p.currency)}/mo · $0 Viewing Fee</b>`);
      markers.push(m);
    });
  }

  function initMap() {
    if (!window.L) return;
    map = L.map("propertyMap", { scrollWheelZoom: false }).setView([-17.805, 31.062], 12);
    L.tileLayer("https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}", {
      attribution: "Tiles &copy; Esri &mdash; Source: Esri, HERE, Garmin, OpenStreetMap contributors",
      maxZoom: 19
    }).addTo(map);
    updateMapMarkers(currentList);
    setTimeout(() => map && map.invalidateSize(), 150);
  }

  async function openPropertyPreview(id) {
    const res = await S.api(`/properties/${id}`);
    if (!res.ok || !res.property) {
      S.showToast(res.error || "Could not load property details.");
      return;
    }
    const p = res.property;
    const savedFee = 50 + Math.round(p.price * 0.3);
    document.getElementById("pubModalBody").innerHTML = `
      <span class="eyebrow"><span class="eyebrow-dot"></span> ${p.verificationStatus === "Verified" ? "ADMIN VERIFIED PROPERTY" : "PENDING OWNERSHIP VERIFICATION"}</span>
      <h2 style="margin:6px 0">${esc(p.title)}</h2>
      <p style="margin:0;color:var(--muted);font-size:12px">⌖ ${esc(p.address)} · Landlord: <strong>${esc(p.landlordName)}</strong></p>
      <img class="modal-hero" src="${esc(S.mediaUrl(p.images[0]))}" alt="${esc(p.title)}">
      <p style="font-size:12.5px;line-height:1.55">${esc(p.description)}</p>
      <div class="modal-cards">
        <div class="mini-box">
          <h4>Utility Scorecard</h4>
          <div class="cost-row"><span>Water:</span><strong>${esc(p.water || "Not specified")}</strong></div>
          <div class="cost-row"><span>Power:</span><strong>${esc(p.power || "Not specified")}</strong></div>
          <div class="cost-row"><span>Security:</span><strong>${esc(p.security || "Not specified")}</strong></div>
          <div class="cost-row"><span>Parking:</span><strong>${p.parking} bay(s)</strong></div>
        </div>
        <div class="mini-box">
          <h4>Transparent Costs</h4>
          <div class="cost-row"><span>Monthly Rent:</span><strong>${money(p.price, p.currency)}</strong></div>
          <div class="cost-row"><span>Deposit:</span><strong>${money(p.deposit, p.currency)}</strong></div>
          <div class="cost-row"><span>Viewing Fee:</span><strong style="color:var(--green)">$0</strong></div>
          <div class="cost-row saved"><span>Saved vs. Agents:</span><strong>~${money(savedFee, p.currency)}</strong></div>
        </div>
      </div>
      ${S.renderConfidenceBlock(p)}
      <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:14px">
        <a class="btn btn-emerald" href="login.html">Sign In to Contact Landlord &amp; Book Viewing →</a>
        <a class="btn" href="login.html?mode=register">Create Tenant Account</a>
      </div>
    `;
    document.getElementById("pubModal").classList.remove("hidden");
  }

  document.getElementById("pubModalClose").addEventListener("click", () => document.getElementById("pubModal").classList.add("hidden"));
  document.getElementById("pubModal").addEventListener("click", e => { if (e.target.id === "pubModal") document.getElementById("pubModal").classList.add("hidden"); });

  document.querySelectorAll(".search-tab[data-tab]").forEach(tab => {
    tab.addEventListener("click", () => {
      document.querySelectorAll(".search-tab[data-tab]").forEach(t => t.classList.remove("active"));
      tab.classList.add("active");
      activeTab = tab.dataset.tab;
      renderListings();
    });
  });

  document.getElementById("pubSearchBtn").addEventListener("click", renderListings);
  document.getElementById("pubAiBtn").addEventListener("click", async () => {
    const q = document.getElementById("pubAiInput").value.trim();
    if (!q) return;
    const res = await S.api("/ai/match", { method: "POST", body: { query: q } });
    if (!res.ok) return S.showToast(res.error || "Matching failed.");
    aiIds = res.ids || [];
    aiText = res.explanation || "";
    aiMatchMap = {};
    (res.matches || []).forEach(m => { aiMatchMap[m.propertyId] = m; });
    renderListings();
  });
  document.getElementById("pubResetFilters").addEventListener("click", () => {
    document.getElementById("pubLoc").value = "Harare";
    document.getElementById("pubType").value = "all";
    document.getElementById("pubPrice").value = "all";
    document.getElementById("pubBeds").value = "all";
    aiIds = null; aiText = ""; aiMatchMap = {};
    renderListings();
  });
  document.getElementById("pubGrid").addEventListener("click", e => {
    const btn = e.target.closest("[data-pub-detail]");
    if (btn) openPropertyPreview(Number(btn.dataset.pubDetail));
  });
  const resetLink = document.getElementById("pubResetDemo");
  if (resetLink) {
    resetLink.addEventListener("click", e => {
      e.preventDefault();
      S.showToast("Live database active. Use `php database/setup.php --reset-demo` on the server to reseed demo data.");
    });
  }

  const params = new URLSearchParams(window.location.search);
  const reason = params.get("reason");
  if (reason === "auth_required") {
    const b = document.getElementById("pubAlertBanner");
    b.innerHTML = `<span>Please sign in to access your portal.</span><a class="btn-sm dark" href="login.html" style="text-decoration:none">Go to Login</a>`;
    b.classList.remove("hidden");
  } else if (reason === "suspended") {
    const b = document.getElementById("pubAlertBanner");
    b.textContent = "Your account has been suspended by an Administrator.";
    b.classList.remove("hidden");
  }

  renderTopNav();
  initMap();
  renderListings();
})();
