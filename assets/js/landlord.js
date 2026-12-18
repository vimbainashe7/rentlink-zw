(async function () {
  const S = window.RentLinkStore;
  const esc = S.esc;
  const money = S.money;

  const auth = await S.requireRole("landlord", "../login.html");
  if (!auth) return;
  if (auth.denied) {
    document.getElementById("accessGuard").innerHTML = `
      <div class="access-denied">
        <span class="pill red">403 · ACCESS DENIED</span>
        <h2>Landlord Portal Restricted</h2>
        <p style="color:var(--muted);font-size:12.5px">You are signed in as <strong>${esc(auth.user.name)} (${esc(auth.user.role)})</strong>. Only authorised landlords can access this portal.</p>
        <a class="btn btn-primary" href="${S.getPortalPath(auth.user.role, false)}">Return to My Authorised Portal</a>
      </div>`;
    return;
  }

  let currentUser = auth.user;
  document.getElementById("portalShell").classList.remove("hidden");

  let activeSec = "dashboard";
  let activeThreadId = null;
  let analyticsDays = 30;
  let wizardStep = 1;
  let draftProp = freshDraft();

  function freshDraft() {
    return {
      title: "",
      description: "",
      type: "Apartment",
      category: "Residential",
      province: "Harare",
      city: "Harare",
      suburb: "Avondale",
      address: "",
      coords: [-17.798, 31.036],
      price: 450,
      currency: "USD",
      deposit: 450,
      additionalCharges: "ZESA prepaid meter",
      beds: 2,
      baths: 1,
      areaSqm: 95,
      parking: 1,
      amenities: ["Borehole", "Walled & Gated"],
      water: "Borehole + storage tank",
      power: "ZESA prepaid + solar backup",
      security: "24/7 Guard & electric gate",
      images: [
        "https://images.unsplash.com/photo-1600585154526-990dced4db0d?w=900&auto=format&fit=crop",
        "https://images.unsplash.com/photo-1600566753190-17f0baa2a6c3?w=900&auto=format&fit=crop"
      ],
      virtualTourUrl: "",
      verificationDoc: "",
      availableDate: "2027-01-01",
      occupancyStatus: "Vacant",
      viewingAvailability: "Mon–Sat, 09:00–17:00"
    };
  }

  async function refreshUser() {
    const [me, propRes, enqRes, viewRes, appRes, notifRes] = await Promise.all([
      S.fetchSession(),
      S.api("/properties?scope=mine"),
      S.api("/enquiries"),
      S.api("/viewings"),
      S.api("/applications"),
      S.api("/notifications")
    ]);
    if (me) currentUser = me;
    document.getElementById("topAvatar").src = currentUser.avatar;
    document.getElementById("topName").textContent = currentUser.name;

    const myProps = propRes.ok ? (propRes.properties || []) : [];
    const myMsgs = enqRes.ok ? (enqRes.enquiries || []) : [];
    const myViews = (viewRes.ok ? (viewRes.viewings || []) : []).filter(v => v.status === "Requested");
    const myApps = appRes.ok ? (appRes.applications || []) : [];
    const unread = (notifRes.ok ? (notifRes.notifications || []) : []).filter(n => !n.read);

    document.getElementById("cntProps").textContent = myProps.length;
    document.getElementById("cntMsg").textContent = myMsgs.length;
    document.getElementById("cntView").textContent = myViews.length;
    document.getElementById("cntApps").textContent = myApps.length;
    document.getElementById("cntNotif").textContent = unread.length;
    document.getElementById("notifDot").style.display = unread.length ? "block" : "none";

    return { myProps, myMsgs, myViews, myApps, notifications: notifRes.ok ? notifRes.notifications : [] };
  }

  async function renderDashboard() {
    document.getElementById("landlordMain").innerHTML = `<div class="card"><p style="color:var(--muted)">Loading portfolio metrics...</p></div>`;
    const [state, anaRes] = await Promise.all([refreshUser(), S.api("/analytics/landlord?days=30")]);
    const props = state.myProps;
    const summary = anaRes.ok ? anaRes.summary : {};
    const daily = anaRes.ok ? (anaRes.dailyViews || []) : [];
    const maxDay = Math.max(1, ...daily.map(d => d.count));
    const topProp = [...props].sort((a, b) => (b.viewsCount || 0) - (a.viewsCount || 0))[0];

    document.getElementById("landlordMain").innerHTML = `
      <section class="page-heading">
        <div>
          <div class="eyebrow"><span class="eyebrow-dot"></span> LANDLORD PORTFOLIO DASHBOARD</div>
          <h1>${esc(currentUser.businessName || currentUser.name)}</h1>
          <p>Manage your listings, confirm availability, and coordinate $0-fee viewings directly with prospective tenants.</p>
        </div>
        <button class="btn btn-primary" id="ldAddBtn" type="button">＋ Add New Property</button>
      </section>
      ${currentUser.verificationStatus !== "Verified" ? `<div class="banner warn"><span>⚠ Your landlord identity verification is currently <strong>${esc(currentUser.verificationStatus)}</strong>. Submit documents under Property Verification so Admins can review your account.</span><button class="btn-sm" id="goVerifBtn" type="button">Verify Now</button></div>` : ""}
      ${(summary.requiringReconfirmation || 0) > 0 ? `<div class="banner warn"><span>⚠ <strong>${summary.requiringReconfirmation} listing(s)</strong> require availability reconfirmation to stay visible in tenant search.</span><button class="btn-sm" id="goPropsConfirm" type="button">Review Listings</button></div>` : ""}
      <div class="stats-grid">
        <div class="stat-card"><small>Active Listings <span class="pill green">Live</span></small><strong>${summary.activeListings ?? props.length}</strong><span class="sub">${summary.approvedListings ?? 0} admin verified</span></div>
        <div class="stat-card"><small>Enquiries (30d) <span class="pill blue">Direct</span></small><strong>${summary.totalEnquiries ?? 0}</strong><span class="sub">${summary.unansweredEnquiries ?? 0} awaiting reply</span></div>
        <div class="stat-card"><small>Pending Viewings <span class="pill amber">Action</span></small><strong style="color:var(--amber)">${state.myViews.length}</strong><span class="sub">${summary.confirmedViewings ?? 0} confirmed · $0 fee</span></div>
        <div class="stat-card"><small>Property Views (30d)</small><strong>${summary.totalViews ?? 0}</strong><span class="sub">Recorded database impressions</span></div>
      </div>

      <div class="dash-charts">
        <div class="card" style="margin-bottom:0">
          <div style="display:flex;justify-content:space-between;align-items:center">
            <h3 style="margin:0">7-Day Tenant Views (Live DB)</h3>
            <span class="pill green">Real Events</span>
          </div>
          <div class="chart-bars">
            ${daily.map(b => {
              const pct = Math.max(8, Math.round((b.count / maxDay) * 100));
              const peak = b.count > 0 && b.count === maxDay;
              return `<div class="bar-col" title="${esc(b.date)}: ${b.count} views"><div class="bar-fill ${peak ? "peak" : ""}" style="height:${b.count ? pct : 6}%"></div><small>${esc(b.label)} (${b.count})</small></div>`;
            }).join("")}
          </div>
        </div>

        <div class="card" style="margin-bottom:0">
          <h3 style="margin:0 0 10px">Best Performing Property</h3>
          ${topProp ? `
            <div style="display:flex;gap:12px;align-items:center">
              <img src="${esc(S.mediaUrl(topProp.images[0]))}" style="width:94px;height:76px;border-radius:10px;object-fit:cover" alt="">
              <div style="min-width:0">
                <strong style="display:block;font:700 13.5px Manrope">${esc(topProp.title)}</strong>
                <small style="color:var(--muted);display:block;margin:2px 0 6px">${esc(topProp.suburb)} · ${money(topProp.price, topProp.currency)}/mo</small>
                <span class="pill green">${topProp.viewsCount || 0} views</span>
              </div>
            </div>
            <div style="margin-top:12px;padding-top:10px;border-top:1px solid var(--line);display:flex;justify-content:space-between;align-items:center">
              <small style="color:var(--muted)">Verification: <b>${esc(topProp.verificationStatus)}</b></small>
              <button class="btn-sm" data-edit-prop="${topProp.id}" type="button">Edit Listing</button>
            </div>
          ` : `<p style="color:var(--muted);font-size:12px">Add your first property to track performance.</p>`}
        </div>
      </div>

      <div class="card">
        <h3>My Portfolio Snapshot</h3>
        ${props.length ? `<div class="list-stack">${props.slice(0, 5).map(p => `
          <div class="row-item">
            <div class="row-main">
              <img src="${esc(S.mediaUrl(p.images[0]))}" alt="">
              <div>
                <strong>${esc(p.title)}</strong> · ${money(p.price, p.currency)}/mo
                <div style="font-size:10.5px;color:var(--muted)">${esc(p.suburb)} · Publication: <b>${esc(p.publicationStatus)}</b> · Verification: <b>${esc(p.verificationStatus)}</b></div>
              </div>
            </div>
            <button class="btn-sm" data-edit-prop="${p.id}" type="button">Manage</button>
          </div>`).join("")}</div>` : `<div class="empty-state"><h3>No properties listed yet</h3><button class="btn btn-primary" id="ldEmptyAdd" type="button">Create First Listing</button></div>`}
      </div>
    `;
    document.getElementById("ldAddBtn").addEventListener("click", () => navigate("add"));
    if (document.getElementById("goVerifBtn")) document.getElementById("goVerifBtn").addEventListener("click", () => navigate("verification"));
    if (document.getElementById("goPropsConfirm")) document.getElementById("goPropsConfirm").addEventListener("click", () => navigate("properties"));
    if (document.getElementById("ldEmptyAdd")) document.getElementById("ldEmptyAdd").addEventListener("click", () => navigate("add"));
  }

  async function renderProperties() {
    const res = await S.api("/properties?scope=mine");
    const props = res.ok ? (res.properties || []) : [];
    document.getElementById("landlordMain").innerHTML = `
      <section class="page-heading">
        <div>
          <div class="eyebrow"><span class="eyebrow-dot"></span> MY PROPERTIES &amp; LISTINGS</div>
          <h1>Manage <span>My Listings</span></h1>
          <p>Publication status is separate from Admin Verification. Confirm availability periodically to keep listings live.</p>
        </div>
        <button class="btn btn-primary" id="mpAddBtn" type="button">＋ Add Property</button>
      </section>
      <div class="list-stack">
        ${props.length ? props.map(p => {
          const vCls = p.verificationStatus === "Verified" ? "green" : (p.verificationStatus === "Rejected" || p.verificationStatus === "Suspended" ? "red" : "amber");
          const pubCls = p.publicationStatus === "Published" ? "green" : (p.publicationStatus === "Rented" ? "blue" : "amber");
          const needsConfirm = p.confidence && p.confidence.requiresReconfirmation;
          return `
            <div class="row-item">
              <div class="row-main">
                <img src="${esc(S.mediaUrl(p.images[0]))}" alt="">
                <div>
                  <strong>${esc(p.title)}</strong> · <span style="color:var(--green);font-weight:700">${money(p.price, p.currency)}/mo</span>
                  <div style="font-size:10.5px;color:var(--muted);margin:3px 0">${esc(p.address)} · ${p.viewsCount || 0} views · Confirmed: ${esc(p.lastAvailabilityConfirmedAt ? p.lastAvailabilityConfirmedAt.slice(0, 10) : "Never")}</div>
                  <div style="display:flex;gap:5px;flex-wrap:wrap">
                    <span class="pill ${pubCls}">Listing: ${esc(p.publicationStatus)}</span>
                    <span class="pill ${vCls}">Verification: ${esc(p.verificationStatus)}</span>
                    ${p.occupancyStatus === "Rented" ? `<span class="pill dark">Rented Out</span>` : ""}
                    ${needsConfirm ? `<span class="pill amber">Reconfirmation Required</span>` : ""}
                  </div>
                  ${p.rejectionReason ? `<div style="font-size:10px;color:var(--red);margin-top:4px">Admin Note: ${esc(p.rejectionReason)}</div>` : ""}
                  ${p.aiFlag ? `<div style="font-size:10px;color:var(--amber);margin-top:4px">⚠ ${esc(p.aiFlag)}</div>` : ""}
                </div>
              </div>
              <div style="display:flex;gap:6px;flex-wrap:wrap">
                <button class="btn-sm primary" data-confirm-avail="${p.id}" type="button">Confirm Available</button>
                <button class="btn-sm" data-edit-prop="${p.id}" type="button">Edit</button>
                ${p.publicationStatus === "Published" ? `<button class="btn-sm" data-pub-state="${p.id}:Paused" type="button">Pause</button>` : `<button class="btn-sm" data-pub-state="${p.id}:Published" type="button">Publish</button>`}
                ${p.occupancyStatus !== "Rented" ? `<button class="btn-sm" data-pub-state="${p.id}:Rented" type="button">Mark Rented</button>` : `<button class="btn-sm" data-pub-state="${p.id}:Vacant" type="button">Mark Vacant</button>`}
              </div>
            </div>`;
        }).join("") : `<div class="empty-state"><h3>No properties found</h3></div>`}
      </div>
    `;
    document.getElementById("mpAddBtn").addEventListener("click", () => navigate("add"));
  }

  function saveWizardStepInputs() {
    if (wizardStep === 1) {
      draftProp.title = document.getElementById("wTitle").value.trim();
      draftProp.type = document.getElementById("wType").value;
      draftProp.category = document.getElementById("wCat").value;
      draftProp.description = document.getElementById("wDesc").value.trim();
    } else if (wizardStep === 2) {
      draftProp.province = document.getElementById("wProv").value.trim();
      draftProp.city = document.getElementById("wCity").value.trim();
      draftProp.suburb = document.getElementById("wSuburb").value.trim();
      draftProp.address = document.getElementById("wAddr").value.trim();
      const mapCoords = {
        Borrowdale: [-17.756, 31.088], Avondale: [-17.798, 31.036], Greendale: [-17.813, 31.124],
        "Mount Pleasant": [-17.772, 31.045], Highlands: [-17.801, 31.091], Eastlea: [-17.826, 31.078],
        Belgravia: [-17.804, 31.043], "Harare CBD": [-17.831, 31.049], Pomona: [-17.742, 31.066]
      };
      draftProp.coords = mapCoords[draftProp.suburb] || [-17.81, 31.06];
    } else if (wizardStep === 3) {
      draftProp.price = Number(document.getElementById("wPrice").value) || 0;
      draftProp.currency = document.getElementById("wCurr").value;
      draftProp.deposit = Number(document.getElementById("wDep").value) || 0;
      draftProp.additionalCharges = document.getElementById("wCharges").value.trim();
    } else if (wizardStep === 4) {
      draftProp.beds = Number(document.getElementById("wBeds").value) || 0;
      draftProp.baths = Number(document.getElementById("wBaths").value) || 1;
      draftProp.areaSqm = Number(document.getElementById("wSqm").value) || 80;
      draftProp.parking = Number(document.getElementById("wPark").value) || 0;
      draftProp.water = document.getElementById("wWater").value.trim();
      draftProp.power = document.getElementById("wPower").value.trim();
      draftProp.security = document.getElementById("wSec").value.trim();
      draftProp.amenities = [...document.querySelectorAll('input[name="wAmen"]:checked')].map(c => c.value);
    } else if (wizardStep === 5) {
      const img1 = document.getElementById("wImg1").value.trim();
      const img2 = document.getElementById("wImg2").value.trim();
      draftProp.images = [img1, img2].filter(Boolean);
      if (!draftProp.images.length) draftProp.images = ["https://images.unsplash.com/photo-1600585154340-be6161a56a0c?w=900&auto=format&fit=crop"];
      draftProp.virtualTourUrl = document.getElementById("wTour").value.trim();
    } else if (wizardStep === 6) {
      draftProp.verificationDoc = document.getElementById("wDoc").value.trim();
    } else if (wizardStep === 7) {
      draftProp.availableDate = document.getElementById("wAvail").value;
      draftProp.occupancyStatus = document.getElementById("wOcc").value;
      draftProp.viewingAvailability = document.getElementById("wHours").value.trim();
    }
  }

  function renderAddProperty() {
    const steps = [
      "1. Basic Info", "2. Location", "3. Pricing", "4. Specs",
      "5. Media & Tour", "6. Verification Docs", "7. Availability", "8. Preview & Submit"
    ];

    let stepHtml = "";
    if (wizardStep === 1) {
      stepHtml = `
        <div class="form-grid">
          <div class="field full"><label>PROPERTY TITLE</label><input id="wTitle" value="${esc(draftProp.title)}" placeholder="e.g. Avondale West 2-Bed Garden Flat" required></div>
          <div class="field"><label>PROPERTY TYPE</label><select id="wType">${["Apartment", "House", "Townhouse", "Commercial"].map(t => `<option ${draftProp.type === t ? "selected" : ""}>${t}</option>`).join("")}</select></div>
          <div class="field"><label>RENTAL CATEGORY</label><select id="wCat">${["Residential", "Commercial"].map(c => `<option ${draftProp.category === c ? "selected" : ""}>${c}</option>`).join("")}</select></div>
          <div class="field full">
            <div style="display:flex;justify-content:space-between;align-items:center">
              <label>DESCRIPTION</label>
              <button class="btn-sm primary" id="aiAssistBtn" type="button">✦ Listing Assistant</button>
            </div>
            <textarea id="wDesc" rows="3" placeholder="Enter clear details or click Listing Assistant (uses only details you supplied)...">${esc(draftProp.description)}</textarea>
          </div>
        </div>`;
    } else if (wizardStep === 2) {
      stepHtml = `
        <div class="form-grid">
          <div class="field"><label>PROVINCE</label><input id="wProv" value="${esc(draftProp.province)}"></div>
          <div class="field"><label>CITY</label><input id="wCity" value="${esc(draftProp.city)}"></div>
          <div class="field"><label>SUBURB</label><select id="wSuburb">${["Avondale", "Borrowdale", "Greendale", "Mount Pleasant", "Highlands", "Eastlea", "Belgravia", "Harare CBD", "Pomona"].map(s => `<option ${draftProp.suburb === s ? "selected" : ""}>${s}</option>`).join("")}</select></div>
          <div class="field"><label>STREET / ADDRESS</label><input id="wAddr" value="${esc(draftProp.address)}" placeholder="e.g. 12 Bath Road, Avondale"></div>
        </div>`;
    } else if (wizardStep === 3) {
      stepHtml = `
        <div class="form-grid">
          <div class="field"><label>MONTHLY RENT</label><input id="wPrice" type="number" min="50" value="${draftProp.price}"></div>
          <div class="field"><label>CURRENCY</label><select id="wCurr"><option ${draftProp.currency === "USD" ? "selected" : ""}>USD</option><option ${draftProp.currency === "ZiG" ? "selected" : ""}>ZiG</option></select></div>
          <div class="field"><label>SECURITY DEPOSIT</label><input id="wDep" type="number" min="0" value="${draftProp.deposit}"></div>
          <div class="field"><label>ADDITIONAL CHARGES</label><input id="wCharges" value="${esc(draftProp.additionalCharges)}"></div>
        </div>`;
    } else if (wizardStep === 4) {
      const amens = ["Borehole", "5kVA Solar", "Fibre Ready", "24/7 Guard", "Walled & Gated", "Pet Friendly", "Generator Backup", "Loading Bay"];
      stepHtml = `
        <div class="form-grid">
          <div class="field"><label>BEDROOMS</label><input id="wBeds" type="number" min="0" value="${draftProp.beds}"></div>
          <div class="field"><label>BATHROOMS</label><input id="wBaths" type="number" min="1" value="${draftProp.baths}"></div>
          <div class="field"><label>FLOOR AREA (m²)</label><input id="wSqm" type="number" min="10" value="${draftProp.areaSqm}"></div>
          <div class="field"><label>PARKING BAYS</label><input id="wPark" type="number" min="0" value="${draftProp.parking}"></div>
          <div class="field"><label>WATER SUPPLY</label><input id="wWater" value="${esc(draftProp.water)}"></div>
          <div class="field"><label>POWER BACKUP</label><input id="wPower" value="${esc(draftProp.power)}"></div>
          <div class="field full"><label>SECURITY</label><input id="wSec" value="${esc(draftProp.security)}"></div>
          <div class="field full"><label>AMENITIES</label><div class="check-grid">${amens.map(a => `<label class="check-pill"><input type="checkbox" name="wAmen" value="${esc(a)}" ${draftProp.amenities.includes(a) ? "checked" : ""}> ${esc(a)}</label>`).join("")}</div></div>
        </div>`;
    } else if (wizardStep === 5) {
      stepHtml = `
        <div class="form-grid">
          <div class="field full">
            <label>UPLOAD PHOTOGRAPH (JPG / PNG / WEBP, MAX 5MB)</label>
            <input id="wFileUpload" type="file" accept="image/jpeg,image/png,image/webp">
          </div>
          <div class="field full"><label>PRIMARY PHOTOGRAPH URL</label><input id="wImg1" value="${esc(draftProp.images[0] || "")}"></div>
          <div class="field full"><label>SECONDARY PHOTOGRAPH URL</label><input id="wImg2" value="${esc(draftProp.images[1] || "")}"></div>
          <div class="field full"><label>VIDEO / VIRTUAL TOUR URL (OPTIONAL)</label><input id="wTour" value="${esc(draftProp.virtualTourUrl)}" placeholder="https://..."></div>
        </div>`;
    } else if (wizardStep === 6) {
      stepHtml = `
        <div class="banner warn"><span>🔒 Ownership documents are stored privately and reviewed strictly by RentLink Administrators. Landlords cannot self-verify listings.</span></div>
        <div class="form-grid">
          <div class="field full"><label>UPLOAD OWNERSHIP / MANDATE DOCUMENT (PDF / JPG / PNG)</label><input id="wDocFile" type="file" accept=".pdf,image/jpeg,image/png"></div>
          <div class="field full"><label>DOCUMENT REFERENCE</label><input id="wDoc" value="${esc(draftProp.verificationDoc)}" placeholder="e.g. Title_Deed_Harare_Lot14.pdf"></div>
        </div>`;
    } else if (wizardStep === 7) {
      stepHtml = `
        <div class="form-grid">
          <div class="field"><label>AVAILABLE DATE</label><input id="wAvail" type="date" value="${esc(draftProp.availableDate)}"></div>
          <div class="field"><label>OCCUPANCY STATUS</label><select id="wOcc"><option ${draftProp.occupancyStatus === "Vacant" ? "selected" : ""}>Vacant</option><option ${draftProp.occupancyStatus === "Occupied (Notice Given)" ? "selected" : ""}>Occupied (Notice Given)</option></select></div>
          <div class="field full"><label>VIEWING AVAILABILITY ($0 FEE)</label><input id="wHours" value="${esc(draftProp.viewingAvailability)}"></div>
        </div>`;
    } else {
      stepHtml = `
        <div class="mini-box" style="margin-bottom:12px">
          <h4>Review Submission</h4>
          <div class="cost-row"><span>Title:</span><strong>${esc(draftProp.title || "(Untitled)")}</strong></div>
          <div class="cost-row"><span>Location:</span><strong>${esc(draftProp.address || draftProp.suburb)}, ${esc(draftProp.city)}</strong></div>
          <div class="cost-row"><span>Rent &amp; Deposit:</span><strong>${money(draftProp.price, draftProp.currency)}/mo · Deposit ${money(draftProp.deposit, draftProp.currency)}</strong></div>
          <div class="cost-row"><span>Specs:</span><strong>${draftProp.beds} beds · ${draftProp.baths} baths · ${draftProp.areaSqm} m²</strong></div>
          <div class="cost-row"><span>Verification Doc:</span><strong>${esc(draftProp.verificationDoc || "Not attached (will be flagged)")}</strong></div>
          <div class="cost-row"><span>Initial Verification Status:</span><strong style="color:var(--amber)">Pending Admin Review</strong></div>
        </div>`;
    }

    document.getElementById("landlordMain").innerHTML = `
      <section class="page-heading">
        <div>
          <div class="eyebrow"><span class="eyebrow-dot"></span> 8-STEP PROPERTY CREATION</div>
          <h1>Add <span>New Property</span></h1>
          <p>Structured submission ensures tenants receive complete, reliable details before travelling.</p>
        </div>
      </section>
      <div class="card">
        <div class="stepper">
          ${steps.map((label, idx) => `<button type="button" class="step-pill ${wizardStep === idx + 1 ? "active" : (wizardStep > idx + 1 ? "done" : "")}" data-step="${idx + 1}">${label}</button>`).join("")}
        </div>
        ${stepHtml}
        <div style="display:flex;justify-content:space-between;margin-top:14px">
          <button class="btn" id="wPrevBtn" type="button" ${wizardStep === 1 ? "disabled" : ""}>← Previous</button>
          ${wizardStep < 8
            ? `<button class="btn btn-primary" id="wNextBtn" type="button">Next Step →</button>`
            : `<button class="btn btn-primary" id="wSubmitBtn" type="button">Submit Property for Moderation</button>`}
        </div>
      </div>
    `;

    if (document.getElementById("aiAssistBtn")) {
      document.getElementById("aiAssistBtn").addEventListener("click", async () => {
        saveWizardStepInputs();
        const res = await S.api("/ai/listing-assistant", { method: "POST", body: draftProp });
        if (!res.ok) return S.showToast(res.error || "Assistant unavailable.");
        document.getElementById("wDesc").value = res.description;
        S.showToast("Description drafted from your supplied details. Please review before saving.");
      });
    }

    if (document.getElementById("wFileUpload")) {
      document.getElementById("wFileUpload").addEventListener("change", async e => {
        const file = e.target.files[0];
        if (!file) return;
        const fd = new FormData();
        fd.append("kind", "image");
        fd.append("file", file);
        const res = await S.api("/uploads/media", { method: "POST", body: fd });
        if (!res.ok) return S.showToast(res.error || "Upload failed.");
        document.getElementById("wImg1").value = res.url;
        S.showToast("Photograph uploaded securely.");
      });
    }

    if (document.getElementById("wDocFile")) {
      document.getElementById("wDocFile").addEventListener("change", async e => {
        const file = e.target.files[0];
        if (!file) return;
        const fd = new FormData();
        fd.append("dimension", "ownership_authority");
        fd.append("file", file);
        const res = await S.api("/uploads/evidence", { method: "POST", body: fd });
        if (!res.ok) return S.showToast(res.error || "Evidence upload failed.");
        document.getElementById("wDoc").value = res.originalName;
        S.showToast(`Document stored privately (retention until ${res.retentionUntil}).`);
      });
    }

    document.querySelectorAll("[data-step]").forEach(btn => btn.addEventListener("click", () => {
      saveWizardStepInputs();
      wizardStep = Number(btn.dataset.step);
      renderAddProperty();
    }));

    document.getElementById("wPrevBtn").addEventListener("click", () => {
      if (wizardStep > 1) { saveWizardStepInputs(); wizardStep--; renderAddProperty(); }
    });

    if (document.getElementById("wNextBtn")) {
      document.getElementById("wNextBtn").addEventListener("click", () => {
        saveWizardStepInputs();
        if (wizardStep === 1 && !draftProp.title) return S.showToast("Please enter a property title.");
        wizardStep++;
        renderAddProperty();
      });
    }

    if (document.getElementById("wSubmitBtn")) {
      document.getElementById("wSubmitBtn").addEventListener("click", async () => {
        if (!draftProp.title || !draftProp.price) return S.showToast("Title and monthly rent are required.");
        const res = await S.api("/properties", { method: "POST", body: draftProp });
        if (!res.ok) return S.showToast(res.error || "Submission failed.");
        wizardStep = 1;
        draftProp = freshDraft();
        await refreshUser();
        S.showToast("Property submitted! Status: Pending Admin Verification.");
        navigate("properties");
      });
    }
  }

  async function renderVerification() {
    const res = await S.api("/properties?scope=mine");
    const props = res.ok ? (res.properties || []) : [];
    document.getElementById("landlordMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> OWNERSHIP &amp; IDENTITY</div><h1>Property <span>Verification</span></h1><p>Identity checks and ownership authority are reviewed separately by RentLink Administrators.</p></div></section>
      <div class="card">
        <h3>Landlord Account Verification: <span class="pill ${currentUser.verificationStatus === "Verified" ? "green" : "amber"}">${esc(currentUser.verificationStatus || "Pending")}</span></h3>
        <form id="landDocForm" class="form-grid" style="margin-top:10px">
          <div class="field"><label>IDENTITY / MANDATE DOCUMENT REFERENCE</label><input id="ldDocInput" value="${esc(currentUser.verificationDoc || "")}" placeholder="e.g. National_ID_and_Deed.pdf" required></div>
          <div class="field" style="justify-content:flex-end"><button class="btn btn-primary" type="submit">Submit for Admin Review</button></div>
        </form>
      </div>
      <div class="card">
        <h3>Property Confidence &amp; Verification Statuses</h3>
        <div class="table-wrap"><table><thead><tr><th>Property</th><th>Document</th><th>Confidence</th><th>Status</th><th>Screening</th></tr></thead><tbody>
          ${props.map(p => `<tr><td><strong>${esc(p.title)}</strong></td><td>${esc(p.verificationDoc || "Missing")}</td><td>${p.confidence ? `${p.confidence.verifiedChecksCount}/${p.confidence.totalChecksCount} verified` : "—"}</td><td><span class="pill ${p.verificationStatus === "Verified" ? "green" : "amber"}">${esc(p.verificationStatus)}</span></td><td>${esc(p.aiFlag || "Clear")}</td></tr>`).join("")}
        </tbody></table></div>
      </div>
    `;
    document.getElementById("landDocForm").addEventListener("submit", async e => {
      e.preventDefault();
      const resDoc = await S.api("/verification/landlord-doc", {
        method: "POST",
        body: { verificationDoc: document.getElementById("ldDocInput").value.trim() }
      });
      if (!resDoc.ok) return S.showToast(resDoc.error || "Submission failed.");
      currentUser = resDoc.user;
      await refreshUser();
      renderVerification();
      S.showToast("Verification document submitted to Admin queue.");
    });
  }

  async function renderMessages() {
    const res = await S.api("/enquiries");
    const threads = res.ok ? (res.enquiries || []) : [];
    if (!activeThreadId && threads.length) activeThreadId = threads[0].id;
    const active = threads.find(t => t.id === activeThreadId) || threads[0];

    document.getElementById("landlordMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> ENQUIRIES &amp; DIRECT CHAT</div><h1>Tenant <span>Messages</span></h1></div></section>
      <div class="messages-layout">
        <div class="thread-list">
          ${threads.length ? threads.map(t => `<button type="button" class="thread-item ${active && active.id === t.id ? "active" : ""}" data-lthread="${t.id}"><img src="${esc(t.tenantAvatar)}" alt=""><div><strong style="font-size:12px">${esc(t.tenantName)}</strong><small style="display:block;font-size:10px;color:var(--muted)">${esc(t.propertyTitle)} · ${esc(t.referenceCode)}</small></div></button>`).join("") : `<div style="padding:20px;color:var(--muted);font-size:12px">No tenant enquiries yet.</div>`}
        </div>
        <div class="chat-panel">
          ${active ? `
            <div class="chat-header">
              <div><strong>${esc(active.tenantName)}</strong> <span class="pill blue">${esc(active.status)}</span><br><small style="color:var(--muted)">${esc(active.propertyTitle)} · ${esc(active.tenantOccupation || "Prospective Tenant")} · Ref: ${esc(active.referenceCode)}</small></div>
            </div>
            <div class="chat-messages" id="lChatMsgs">${active.items.map(m => `<div class="chat-bubble ${m.senderId === currentUser.id ? "me" : "them"}">${esc(m.text)}<span>${esc(m.time)}</span></div>`).join("")}</div>
            <form class="chat-compose" id="lChatForm"><input id="lChatInput" placeholder="Reply directly to tenant..." required><button class="btn btn-primary" type="submit">Send</button></form>`
          : `<div style="padding:40px;text-align:center;color:var(--muted)">Select a tenant conversation.</div>`}
        </div>
      </div>
    `;
    const box = document.getElementById("lChatMsgs");
    if (box) box.scrollTop = box.scrollHeight;
    document.querySelectorAll("[data-lthread]").forEach(b => b.addEventListener("click", () => { activeThreadId = Number(b.dataset.lthread); renderMessages(); }));
    if (document.getElementById("lChatForm")) {
      document.getElementById("lChatForm").addEventListener("submit", async e => {
        e.preventDefault();
        const txt = document.getElementById("lChatInput").value.trim();
        if (!txt) return;
        const sendRes = await S.api(`/enquiries/${active.id}/messages`, { method: "POST", body: { text: txt } });
        if (!sendRes.ok) return S.showToast(sendRes.error || "Could not send reply.");
        renderMessages();
      });
    }
  }

  async function renderViewings() {
    const res = await S.api("/viewings");
    const list = res.ok ? (res.viewings || []) : [];
    document.getElementById("landlordMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> VIEWING MANAGEMENT</div><h1>Viewing <span>Requests</span></h1><p>Confirm, reschedule, reject, or record viewing completion outcomes.</p></div></section>
      <div class="list-stack">
        ${list.length ? list.map(v => {
          const cls = v.status === "Confirmed" || v.status === "Completed" ? "green" : (v.status === "Cancelled" || v.status === "Rejected" || v.status === "No-show" ? "red" : "amber");
          return `
            <div class="row-item">
              <div>
                <strong>${esc(v.propertyTitle)}</strong> · <span class="pill ${cls}">${esc(v.status)}</span>
                ${v.outcome ? `<span class="pill blue">${esc(v.outcome)}</span>` : ""}
                <div style="font-size:11px;color:var(--muted);margin-top:3px">Tenant: <strong>${esc(v.tenantName)}</strong> (${esc(v.tenantIncome || "Not disclosed")}) · 📅 ${esc(v.date)} ${esc(v.time)}</div>
                <div style="font-size:11px;margin-top:2px">${esc(v.notes)}</div>
              </div>
              <div style="display:flex;gap:6px;flex-wrap:wrap">
                ${["Requested", "Rescheduled", "Reschedule requested"].includes(v.status) ? `<button class="btn-sm primary" data-vact="${v.id}:Confirmed" type="button">Confirm</button>` : ""}
                ${v.status === "Confirmed" ? `<button class="btn-sm primary" data-vact="${v.id}:Completed" type="button">Mark Completed</button>` : ""}
                ${!["Cancelled", "Rejected", "Completed", "No-show"].includes(v.status) ? `<button class="btn-sm" data-vact="${v.id}:Rescheduled" type="button">Reschedule</button><button class="btn-sm danger" data-vact="${v.id}:Rejected" type="button">Reject</button>` : ""}
              </div>
            </div>`;
        }).join("") : `<div class="empty-state"><h3>No viewing requests yet</h3></div>`}
      </div>
    `;
  }

  async function renderApplications() {
    const res = await S.api("/applications");
    const apps = res.ok ? (res.applications || []) : [];
    document.getElementById("landlordMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> RENTAL APPLICATIONS</div><h1>Tenant <span>Applications</span></h1></div></section>
      <div class="list-stack">
        ${apps.length ? apps.map(a => `
          <div class="row-item">
            <div>
              <strong>${esc(a.tenantName)}</strong> for <strong>${esc(a.propertyTitle)}</strong> · <span class="pill ${a.status === "Approved" ? "green" : (a.status === "Declined" ? "red" : "amber")}">${esc(a.status)}</span>
              <div style="font-size:11px;color:var(--muted);margin-top:3px">Move-in: ${esc(a.moveInDate)} · Income: ${esc(a.incomeBracket)} · Household: ${esc(a.householdSize)}</div>
              <div style="font-size:11px;margin-top:2px">${esc(a.notes)}</div>
            </div>
            <div style="display:flex;gap:6px">
              <button class="btn-sm primary" data-appact="${a.id}:Approved" type="button">Approve</button>
              <button class="btn-sm danger" data-appact="${a.id}:Declined" type="button">Decline</button>
            </div>
          </div>`).join("") : `<div class="empty-state"><h3>No rental applications yet</h3></div>`}
      </div>
    `;
  }

  async function renderAnalytics() {
    const res = await S.api(`/analytics/landlord?days=${analyticsDays}`);
    if (!res.ok) return S.showToast(res.error || "Could not load analytics.");
    const s = res.summary;
    const f = res.funnel;
    const k = res.pilotKpis || {};
    const props = res.properties || [];

    document.getElementById("landlordMain").innerHTML = `
      <section class="page-heading">
        <div>
          <div class="eyebrow"><span class="eyebrow-dot"></span> LEASING PERFORMANCE ANALYTICS</div>
          <h1>Portfolio <span>Analytics &amp; Funnel</span></h1>
          <p>Calculated strictly from live database records over the selected period (${analyticsDays} days).</p>
        </div>
        <div style="display:flex;gap:6px">
          ${[7, 30, 90].map(d => `<button class="btn-sm ${analyticsDays === d ? "primary" : ""}" data-ana-days="${d}" type="button">Last ${d}d</button>`).join("")}
        </div>
      </section>
      <div class="stats-grid">
        <div class="stat-card"><small>Property Views</small><strong>${f.views}</strong><span class="sub">Direct impressions</span></div>
        <div class="stat-card"><small>Enquiries</small><strong>${f.enquiries}</strong><span class="sub">${f.rates.viewToEnquiryPct !== null ? f.rates.viewToEnquiryPct + "% of views" : "No views yet"}</span></div>
        <div class="stat-card"><small>Viewing Requests</small><strong>${f.viewingRequests}</strong><span class="sub">${f.rates.enquiryToViewingPct !== null ? f.rates.enquiryToViewingPct + "% of enquiries" : "No enquiries yet"}</span></div>
        <div class="stat-card"><small>Completed / Let</small><strong>${f.completedViewings} / ${f.successfulLettings}</strong><span class="sub">Completed viewings / Lettings</span></div>
      </div>
      <div class="card">
        <h3>Pilot Success Metrics (Live Database)</h3>
        <div class="stats-grid" style="margin:8px 0 0">
          <div class="stat-card"><small>Listing Completeness</small><strong>${k.listingCompletenessPct !== null && k.listingCompletenessPct !== undefined ? k.listingCompletenessPct + "%" : "—"}</strong><span class="sub">${k.completeListingsCount ?? 0} of ${k.activeListingsCount ?? 0} active listings</span></div>
          <div class="stat-card"><small>Availability Accuracy</small><strong>${k.availabilityAccuracyPct !== null && k.availabilityAccuracyPct !== undefined ? k.availabilityAccuracyPct + "%" : "—"}</strong><span class="sub">${k.confirmedAvailableCount ?? 0} confirmed within period</span></div>
          <div class="stat-card"><small>Trips Potentially Avoided</small><strong>${k.reportedAvoidedTrips ?? 0}</strong><span class="sub">Reported via tenant feedback</span></div>
          <div class="stat-card"><small>Satisfaction (Ten / Lan)</small><strong>${k.tenantSatisfactionAvg ?? "—"} / ${k.landlordSatisfactionAvg ?? "—"}</strong><span class="sub">Out of 5.0 (${k.totalFeedbackResponses ?? 0} responses)</span></div>
        </div>
      </div>
      <div class="card">
        <h3>Property-Level Performance</h3>
        ${props.length ? `<div class="table-wrap"><table><thead><tr><th>Property</th><th>Suburb</th><th>Views (${analyticsDays}d)</th><th>Enquiries</th><th>Viewing Requests</th><th>Verification</th><th>Occupancy</th></tr></thead><tbody>
          ${props.map(p => `<tr><td><strong>${esc(p.title)}</strong></td><td>${esc(p.suburb)}</td><td>${p.views}</td><td>${p.enquiries}</td><td>${p.viewingRequests}</td><td><span class="pill ${p.verificationStatus === "Verified" ? "green" : "amber"}">${esc(p.verificationStatus)}</span></td><td>${esc(p.occupancyStatus)}</td></tr>`).join("")}
        </tbody></table></div>` : `<div class="empty-state"><h3>No property data yet</h3></div>`}
      </div>
    `;
    document.querySelectorAll("[data-ana-days]").forEach(btn => btn.addEventListener("click", () => {
      analyticsDays = Number(btn.dataset.anaDays);
      renderAnalytics();
    }));
  }

  async function renderNotifications() {
    const res = await S.api("/notifications");
    const list = res.ok ? (res.notifications || []) : [];
    await S.api("/notifications/read-all", { method: "POST" });
    await refreshUser();
    document.getElementById("landlordMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> ALERTS</div><h1>Notifications</h1></div></section>
      <div class="list-stack">${list.length ? list.map(n => `<div class="row-item"><span>${esc(n.text)}</span><small style="color:var(--muted)">${esc(n.time)}</small></div>`).join("") : `<div class="empty-state"><h3>No new alerts</h3></div>`}</div>
    `;
  }

  function renderProfile() {
    const orgs = (currentUser.organisations || []).map(o => `${o.name} (${o.org_role})`).join(", ");
    document.getElementById("landlordMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> PROFILE &amp; BUSINESS</div><h1>Landlord <span>Business Details</span></h1></div></section>
      <div class="card">
        <form id="ldProfForm" class="form-grid">
          <div class="field"><label>CONTACT NAME</label><input id="lpName" value="${esc(currentUser.name)}" required></div>
          <div class="field"><label>BUSINESS / PORTFOLIO NAME</label><input id="lpBiz" value="${esc(currentUser.businessName || "")}" required></div>
          <div class="field"><label>PHONE</label><input id="lpPhone" value="${esc(currentUser.phone)}" required></div>
          <div class="field"><label>CAPACITY</label><input value="${esc(currentUser.ownerType || "Property Owner")}" disabled></div>
          ${orgs ? `<div class="field full"><label>ASSIGNED ORGANISATION(S)</label><input value="${esc(orgs)}" disabled></div>` : ""}
          <div class="field full"><button class="btn btn-primary" type="submit">Update Business Profile</button></div>
        </form>
      </div>
    `;
    document.getElementById("ldProfForm").addEventListener("submit", async e => {
      e.preventDefault();
      const res = await S.api("/auth/profile", {
        method: "PUT",
        body: {
          name: document.getElementById("lpName").value.trim(),
          businessName: document.getElementById("lpBiz").value.trim(),
          phone: document.getElementById("lpPhone").value.trim()
        }
      });
      if (!res.ok) return S.showToast(res.error || "Update failed.");
      currentUser = res.user;
      await refreshUser();
      S.showToast("Landlord profile saved.");
    });
  }

  function renderSettings() {
    document.getElementById("landlordMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> SECURITY</div><h1>Account <span>Settings</span></h1></div></section>
      <div class="card">
        <h3>Change Password</h3>
        <form id="ldPwForm" class="form-grid">
          <div class="field"><label>NEW PASSWORD</label><input id="ldNewPw" type="password" minlength="6" required></div>
          <div class="field"><label>CONFIRM PASSWORD</label><input id="ldConfPw" type="password" minlength="6" required></div>
          <div class="field full"><button class="btn btn-primary" type="submit">Update Password</button></div>
        </form>
      </div>
      <div class="card">
        <h3>Landlord / Staff Pilot Feedback</h3>
        <form id="ldFbForm" class="form-grid">
          <div class="field"><label>SATISFACTION RATING (1–5)</label><select id="ldFbRating"><option value="5">5 — Very Satisfied</option><option value="4">4 — Satisfied</option><option value="3">3 — Neutral</option><option value="2">2 — Dissatisfied</option><option value="1">1 — Very Dissatisfied</option></select></div>
          <div class="field"><label>COMMENTS</label><input id="ldFbComments" placeholder="Share feedback on enquiry quality and viewing coordination..."></div>
          <div class="field full"><button class="btn btn-primary" type="submit">Submit Landlord Feedback</button></div>
        </form>
      </div>
      <div class="card">
        <h3>Security &amp; Organisation Isolation</h3>
        <p style="font-size:12px;color:var(--muted)">Your account permissions are enforced server-side. You can only manage properties belonging to your account or your assigned organisation.</p>
      </div>
    `;
    document.getElementById("ldPwForm").addEventListener("submit", async e => {
      e.preventDefault();
      const a = document.getElementById("ldNewPw").value;
      const b = document.getElementById("ldConfPw").value;
      if (a !== b) return S.showToast("Passwords do not match.");
      const res = await S.api("/auth/password", { method: "PUT", body: { newPassword: a, confirmPassword: b } });
      S.showToast(res.ok ? "Password updated." : (res.error || "Update failed."));
      if (res.ok) e.target.reset();
    });
    document.getElementById("ldFbForm").addEventListener("submit", async e => {
      e.preventDefault();
      const res = await S.api("/feedback", {
        method: "POST",
        body: {
          rating: Number(document.getElementById("ldFbRating").value),
          comments: document.getElementById("ldFbComments").value.trim()
        }
      });
      S.showToast(res.ok ? "Landlord feedback recorded." : (res.error || "Failed to submit feedback."));
      if (res.ok) e.target.reset();
    });
  }

  async function openEditModal(propId) {
    const res = await S.api(`/properties/${propId}?recordView=0`);
    if (!res.ok || !res.property) return S.showToast(res.error || "Could not load property.");
    const p = res.property;
    document.getElementById("landlordModalBody").innerHTML = `
      <span class="eyebrow"><span class="eyebrow-dot"></span> EDIT OWN PROPERTY</span>
      <h2 style="margin:6px 0">${esc(p.title)}</h2>
      <form id="editPropForm" class="form-grid">
        <div class="field full"><label>TITLE</label><input id="epTitle" value="${esc(p.title)}" required></div>
        <div class="field"><label>MONTHLY RENT (${esc(p.currency)})</label><input id="epPrice" type="number" value="${p.price}" required></div>
        <div class="field"><label>DEPOSIT (${esc(p.currency)})</label><input id="epDep" type="number" value="${p.deposit}" required></div>
        <div class="field full"><label>DESCRIPTION</label><textarea id="epDesc" rows="3">${esc(p.description)}</textarea></div>
        <div class="field full"><button class="btn btn-primary" type="submit">Save Changes</button></div>
      </form>
    `;
    document.getElementById("landlordModal").classList.remove("hidden");
    document.getElementById("editPropForm").addEventListener("submit", async e => {
      e.preventDefault();
      const upd = await S.api(`/properties/${propId}`, {
        method: "PUT",
        body: {
          title: document.getElementById("epTitle").value.trim(),
          price: Number(document.getElementById("epPrice").value),
          deposit: Number(document.getElementById("epDep").value),
          description: document.getElementById("epDesc").value.trim()
        }
      });
      if (!upd.ok) return S.showToast(upd.error || "Update failed.");
      document.getElementById("landlordModal").classList.add("hidden");
      renderProperties();
      S.showToast("Property updated.");
    });
  }

  function navigate(sec) {
    activeSec = sec;
    document.querySelectorAll("[data-sec]").forEach(b => b.classList.toggle("active", b.dataset.sec === sec));
    const sb = document.getElementById("sidebar");
    if (sb) sb.classList.remove("open");
    document.getElementById("crumbText").textContent = sec.charAt(0).toUpperCase() + sec.slice(1);
    if (sec === "dashboard") renderDashboard();
    else if (sec === "properties") renderProperties();
    else if (sec === "add") renderAddProperty();
    else if (sec === "verification") renderVerification();
    else if (sec === "messages") renderMessages();
    else if (sec === "viewings") renderViewings();
    else if (sec === "applications") renderApplications();
    else if (sec === "analytics") renderAnalytics();
    else if (sec === "notifications") renderNotifications();
    else if (sec === "profile") renderProfile();
    else if (sec === "settings") renderSettings();
  }

  document.querySelectorAll("[data-sec]").forEach(btn => btn.addEventListener("click", () => navigate(btn.dataset.sec)));
  document.getElementById("topNotifBtn").addEventListener("click", () => navigate("notifications"));
  const mobBtn = document.getElementById("mobileMenu");
  if (mobBtn) mobBtn.addEventListener("click", () => document.getElementById("sidebar")?.classList.toggle("open"));
  document.getElementById("logoutBtn").addEventListener("click", () => S.logout("../index.html"));
  document.getElementById("landlordModalClose").addEventListener("click", () => document.getElementById("landlordModal").classList.add("hidden"));

  document.getElementById("landlordMain").addEventListener("click", async e => {
    const edit = e.target.closest("[data-edit-prop]");
    if (edit) { openEditModal(Number(edit.dataset.editProp)); return; }

    const confirmBtn = e.target.closest("[data-confirm-avail]");
    if (confirmBtn) {
      const pid = Number(confirmBtn.dataset.confirmAvail);
      const res = await S.api(`/properties/${pid}/confirm-availability`, { method: "POST", body: {} });
      if (!res.ok) return S.showToast(res.error || "Could not confirm availability.");
      renderProperties();
      S.showToast("Availability confirmed and timestamp updated.");
      return;
    }

    const pub = e.target.closest("[data-pub-state]");
    if (pub) {
      const [idStr, target] = pub.dataset.pubState.split(":");
      const body = (target === "Rented" || target === "Vacant")
        ? { occupancyStatus: target }
        : { publicationStatus: target };
      const res = await S.api(`/properties/${Number(idStr)}`, { method: "PUT", body });
      if (!res.ok) return S.showToast(res.error || "Could not update listing.");
      renderProperties();
      S.showToast(`Listing updated: ${target}`);
      return;
    }

    const vact = e.target.closest("[data-vact]");
    if (vact) {
      const [vid, status] = vact.dataset.vact.split(":");
      const payload = { status };
      if (status === "Completed") payload.outcome = "Interested";
      const res = await S.api(`/viewings/${Number(vid)}`, { method: "PUT", body: payload });
      if (!res.ok) return S.showToast(res.error || "Could not update viewing.");
      await refreshUser();
      renderViewings();
      S.showToast(`Viewing ${status}.`);
      return;
    }

    const aact = e.target.closest("[data-appact]");
    if (aact) {
      const [aid, status] = aact.dataset.appact.split(":");
      const res = await S.api(`/applications/${Number(aid)}`, { method: "PUT", body: { status } });
      if (!res.ok) return S.showToast(res.error || "Could not update application.");
      await refreshUser();
      renderApplications();
      S.showToast(`Application ${status}.`);
    }
  });

  await refreshUser();
  navigate("dashboard");
})();
