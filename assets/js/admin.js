(async function () {
  const S = window.RentLinkStore;
  const esc = S.esc;
  const money = S.money;

  const auth = await S.requireRole("admin", "../login.html");
  if (!auth) return;
  if (auth.denied) {
    document.getElementById("accessGuard").innerHTML = `
      <div class="access-denied">
        <span class="pill red">403 · ACCESS DENIED</span>
        <h2>Administrator Portal Restricted</h2>
        <p style="color:var(--muted);font-size:12.5px">Access attempt by <strong>${esc(auth.user.name)} (${esc(auth.user.role)})</strong> was blocked and recorded in the security audit log.</p>
        <a class="btn btn-primary" href="${S.getPortalPath(auth.user.role, false)}">Return to My Authorised Portal</a>
      </div>`;
    return;
  }

  let currentUser = auth.user;
  document.getElementById("portalShell").classList.remove("hidden");
  let activeSec = "dashboard";
  let propFilter = "all";

  async function refreshBadges() {
    document.getElementById("sideAvatar").src = currentUser.avatar;
    document.getElementById("topAvatar").src = currentUser.avatar;
    document.getElementById("sideName").textContent = currentUser.name;
    document.getElementById("topName").textContent = currentUser.name;
    document.getElementById("sideRole").textContent = currentUser.adminRole || "Super Admin";

    const [uRes, pRes, rRes] = await Promise.all([
      S.api("/admin/users"),
      S.api("/properties?scope=admin"),
      S.api("/admin/reports")
    ]);
    const users = uRes.ok ? (uRes.users || []) : [];
    const props = pRes.ok ? (pRes.properties || []) : [];
    const reports = rRes.ok ? (rRes.reports || []) : [];

    document.getElementById("cntUsers").textContent = users.length;
    document.getElementById("cntLanVer").textContent = users.filter(u => u.role === "landlord" && u.verificationStatus === "Pending").length;
    document.getElementById("cntPropPend").textContent = props.filter(p => p.verificationStatus === "Pending").length;
    document.getElementById("cntRep").textContent = reports.filter(r => r.status !== "Resolved" && r.status !== "Dismissed").length;
    document.getElementById("cntAi").textContent = props.filter(p => p.aiFlag).length;
    return { users, props, reports };
  }

  async function renderDashboard() {
    document.getElementById("adminMain").innerHTML = `<div class="card"><p style="color:var(--muted)">Loading platform governance metrics...</p></div>`;
    const [anaRes, auditRes] = await Promise.all([
      S.api("/analytics/admin?days=30"),
      S.api("/admin/audit-logs")
    ]);
    const s = anaRes.ok ? anaRes.summary : {};
    const k = anaRes.ok ? (anaRes.pilotKpis || {}) : {};
    const daily = anaRes.ok ? (anaRes.dailyViews || []) : [];
    const maxDay = Math.max(1, ...daily.map(d => d.count));
    const logs = auditRes.ok ? (auditRes.auditLogs || []) : [];
    const verifiedPct = s.totalListings ? Math.round((s.verifiedListings / s.totalListings) * 100) : 0;

    document.getElementById("adminMain").innerHTML = `
      <section class="page-heading">
        <div>
          <div class="eyebrow"><span class="eyebrow-dot"></span> PLATFORM GOVERNANCE &amp; CONTROL</div>
          <h1>Administrator <span>Dashboard</span></h1>
          <p>Central oversight of users, ownership verifications, moderation alerts, complaints, and immutable audit logs.</p>
        </div>
      </section>
      <div class="stats-grid">
        <div class="stat-card"><small>Total Users</small><strong>${s.totalUsers ?? 0}</strong><span class="sub">${s.activeTenants ?? 0} tenants · ${s.activeLandlords ?? 0} landlords</span></div>
        <div class="stat-card"><small>Total Listings</small><strong>${s.totalListings ?? 0}</strong><span class="sub">${s.verifiedListings ?? 0} verified across Harare</span></div>
        <div class="stat-card"><small>Pending Verification</small><strong style="color:var(--amber)">${s.pendingListings ?? 0}</strong><span class="sub">Properties awaiting review</span></div>
        <div class="stat-card"><small>Open Reports</small><strong style="color:var(--red)">${s.openReports ?? 0}</strong><span class="sub">${s.viewingRequests ?? 0} viewing requests (30d)</span></div>
      </div>

      <div class="dash-charts">
        <div class="card" style="margin-bottom:0">
          <div style="display:flex;justify-content:space-between;align-items:center">
            <h3 style="margin:0">7-Day Platform Listing Views (Live DB)</h3>
            <span class="pill dark">Real Events</span>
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
          <h3 style="margin:0 0 8px">Listing Verification Ratio</h3>
          <div class="donut-wrap">
            <svg width="110" height="110" viewBox="0 0 36 36" aria-hidden="true">
              <circle cx="18" cy="18" r="15.5" fill="none" stroke="#212c26" stroke-width="4.5"></circle>
              <circle cx="18" cy="18" r="15.5" fill="none" stroke="#a3e635" stroke-width="4.5" stroke-dasharray="${verifiedPct} ${100 - verifiedPct}" stroke-dashoffset="25"></circle>
              <text x="18" y="20.5" text-anchor="middle" font-size="7.5" font-weight="800" fill="#f1f6f3">${verifiedPct}%</text>
            </svg>
            <div class="donut-legend">
              <div><i style="background:var(--green)"></i> Verified (${s.verifiedListings ?? 0})</div>
              <div><i style="background:var(--amber)"></i> Pending (${s.pendingListings ?? 0})</div>
              <div><i style="background:var(--red)"></i> Open Reports (${s.openReports ?? 0})</div>
            </div>
          </div>
        </div>
      </div>

      <div class="card">
        <h3>Mashonaland Pilot KPI Scorecard (Live DB)</h3>
        <div class="stats-grid" style="margin:8px 0 0">
          <div class="stat-card"><small>Listing Completeness</small><strong>${k.listingCompletenessPct !== null && k.listingCompletenessPct !== undefined ? k.listingCompletenessPct + "%" : "—"}</strong><span class="sub">${k.completeListingsCount ?? 0} / ${k.activeListingsCount ?? 0} active complete</span></div>
          <div class="stat-card"><small>Availability Accuracy</small><strong>${k.availabilityAccuracyPct !== null && k.availabilityAccuracyPct !== undefined ? k.availabilityAccuracyPct + "%" : "—"}</strong><span class="sub">${k.confirmedAvailableCount ?? 0} confirmed on time</span></div>
          <div class="stat-card"><small>Avoided Unnecessary Trips</small><strong>${k.reportedAvoidedTrips ?? 0}</strong><span class="sub">Reported by pilot tenants</span></div>
          <div class="stat-card"><small>Satisfaction (Ten / Lan)</small><strong>${k.tenantSatisfactionAvg ?? "—"} / ${k.landlordSatisfactionAvg ?? "—"}</strong><span class="sub">${k.totalFeedbackResponses ?? 0} feedback response(s)</span></div>
        </div>
      </div>

      <div class="card">
        <h3>Recent Platform Activity (Audit Log)</h3>
        <div class="table-wrap"><table><thead><tr><th>Time</th><th>Actor</th><th>Action</th><th>Target</th></tr></thead><tbody>
          ${logs.slice(0, 8).map(l => `<tr><td>${esc(l.time)}</td><td><strong>${esc(l.actor)}</strong></td><td><span class="pill blue">${esc(l.action)}</span></td><td>${esc(l.target)}</td></tr>`).join("")}
        </tbody></table></div>
      </div>
    `;
  }

  async function renderUsers() {
    const res = await S.api("/admin/users");
    const users = res.ok ? (res.users || []) : [];
    document.getElementById("adminMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> USER MANAGEMENT</div><h1>Users &amp; <span>Account Controls</span></h1><p>Search registered tenants/landlords and suspend or reactivate accounts.</p></div></section>
      <div class="card">
        <div class="field" style="max-width:340px"><label>SEARCH USERS</label><input id="uSearch" placeholder="Filter by name, email or role..."></div>
        <div class="table-wrap" id="uTableWrap"></div>
      </div>
    `;

    const draw = () => {
      const q = document.getElementById("uSearch").value.toLowerCase().trim();
      const rows = users.filter(u => !q || `${u.name} ${u.email} ${u.role} ${u.status}`.toLowerCase().includes(q));
      document.getElementById("uTableWrap").innerHTML = `<table><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Verification</th><th>Status</th><th>Action</th></tr></thead><tbody>
        ${rows.map(u => `
          <tr>
            <td><strong>${esc(u.name)}</strong></td>
            <td>${esc(u.email)}</td>
            <td><span class="pill ${u.role === "admin" ? "dark" : (u.role === "landlord" ? "blue" : "green")}">${esc(u.role)}</span></td>
            <td>${u.role === "landlord" ? esc(u.verificationStatus || "Pending") : "N/A"}</td>
            <td><span class="pill ${u.status === "Active" ? "green" : "red"}">${esc(u.status)}</span></td>
            <td>${u.role !== "admin" ? (u.status === "Active"
              ? `<button class="btn-sm danger" data-user-toggle="${u.id}:Suspended" type="button">Suspend</button>`
              : `<button class="btn-sm primary" data-user-toggle="${u.id}:Active" type="button">Reactivate</button>`) : `<small style="color:var(--muted)">Protected</small>`}</td>
          </tr>`).join("")}
      </tbody></table>`;
    };
    document.getElementById("uSearch").addEventListener("input", draw);
    draw();
  }

  async function renderLandlords() {
    const res = await S.api("/admin/users");
    const list = (res.ok ? (res.users || []) : []).filter(u => u.role === "landlord");
    document.getElementById("adminMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> LANDLORD VERIFICATION</div><h1>Identity &amp; <span>Mandate Reviews</span></h1><p>Approve or reject advertiser identity separately from individual property ownership checks.</p></div></section>
      <div class="list-stack">
        ${list.map(u => `
          <div class="row-item">
            <div>
              <strong>${esc(u.name)}</strong> · ${esc(u.businessName || "")} (${esc(u.ownerType || "")})
              <div style="font-size:11px;color:var(--muted);margin-top:3px">Document: <strong>${esc(u.verificationDoc || "None uploaded")}</strong></div>
              <span class="pill ${u.verificationStatus === "Verified" ? "green" : (u.verificationStatus === "Rejected" ? "red" : "amber")}" style="margin-top:4px">${esc(u.verificationStatus || "Pending")}</span>
            </div>
            <div style="display:flex;gap:6px">
              <button class="btn-sm primary" data-lan-ver="${u.id}:Verified" type="button">Approve</button>
              <button class="btn-sm danger" data-lan-ver="${u.id}:Rejected" type="button">Reject</button>
            </div>
          </div>`).join("")}
      </div>
    `;
  }

  async function renderProperties() {
    const res = await S.api("/properties?scope=admin");
    const allProps = res.ok ? (res.properties || []) : [];
    const list = propFilter === "all" ? allProps : allProps.filter(p => p.verificationStatus === propFilter);
    document.getElementById("adminMain").innerHTML = `
      <section class="page-heading">
        <div>
          <div class="eyebrow"><span class="eyebrow-dot"></span> LISTING MODERATION</div>
          <h1>Property <span>Verification &amp; Moderation</span></h1>
          <p>Review evidence and approve, reject with reasons, request corrections, or suspend listings.</p>
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap">
          ${["all", "Pending", "Verified", "Rejected", "Suspended"].map(f => `<button class="btn-sm ${propFilter === f ? "primary" : ""}" data-pfilter="${f}" type="button">${f === "all" ? "All" : f}</button>`).join("")}
        </div>
      </section>
      <div class="list-stack">
        ${list.map(p => {
          const vCls = p.verificationStatus === "Verified" ? "green" : (p.verificationStatus === "Rejected" || p.verificationStatus === "Suspended" ? "red" : "amber");
          return `
            <div class="row-item">
              <div class="row-main">
                <img src="${esc(S.mediaUrl(p.images[0]))}" alt="">
                <div>
                  <strong>${esc(p.title)}</strong> · ${money(p.price, p.currency)}/mo · <small style="color:var(--muted)">Owner: ${esc(p.landlordName)}</small>
                  <div style="font-size:10.5px;color:var(--muted);margin:3px 0">Doc: ${esc(p.verificationDoc || "Missing")} · Pub: ${esc(p.publicationStatus)} · Confidence: ${p.confidence ? `${p.confidence.verifiedChecksCount}/${p.confidence.totalChecksCount}` : "—"}</div>
                  <span class="pill ${vCls}">Verification: ${esc(p.verificationStatus)}</span>
                  ${p.aiFlag ? `<div style="font-size:10px;color:var(--red);margin-top:3px">⚠ ${esc(p.aiFlag)}</div>` : ""}
                </div>
              </div>
              <div style="display:flex;gap:6px;flex-wrap:wrap">
                <button class="btn-sm primary" data-prop-mod="${p.id}:Verified" type="button">Approve Verification</button>
                <button class="btn-sm" data-prop-mod="${p.id}:Rejected" type="button">Reject / Corrections</button>
                <button class="btn-sm danger" data-prop-mod="${p.id}:Suspended" type="button">Suspend Listing</button>
              </div>
            </div>`;
        }).join("")}
      </div>
    `;
    document.querySelectorAll("[data-pfilter]").forEach(b => b.addEventListener("click", () => {
      propFilter = b.dataset.pfilter;
      renderProperties();
    }));
  }

  async function renderReports() {
    const res = await S.api("/admin/reports");
    const reports = res.ok ? (res.reports || []) : [];
    document.getElementById("adminMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> REPORTS &amp; COMPLAINTS</div><h1>Fraud &amp; <span>Viewing-Fee Reports</span></h1></div></section>
      <div class="list-stack">
        ${reports.length ? reports.map(r => `
          <div class="row-item">
            <div>
              <strong>${esc(r.category)}</strong> · <span class="pill ${r.status === "Resolved" ? "green" : "red"}">${esc(r.status)}</span>
              <div style="font-size:11px;color:var(--muted);margin-top:3px">${r.propertyTitle ? `Property: <b>${esc(r.propertyTitle)}</b> · ` : ""}Reporter: ${esc(r.reporterName)} · Date: ${esc(r.createdAt)}</div>
              <div style="font-size:11.5px;margin-top:3px">${esc(r.details)}</div>
            </div>
            <div style="display:flex;gap:6px">
              ${r.status !== "Resolved" ? `<button class="btn-sm primary" data-rep-res="${r.id}" type="button">Mark Resolved</button>` : ""}
              ${r.propertyId && r.propertyVerificationStatus !== "Suspended" ? `<button class="btn-sm danger" data-prop-mod="${r.propertyId}:Suspended" type="button">Suspend Property</button>` : ""}
            </div>
          </div>`).join("") : `<div class="empty-state"><h3>No complaints</h3></div>`}
      </div>
    `;
  }

  async function renderAI() {
    const res = await S.api("/properties?scope=admin");
    const flagged = (res.ok ? (res.properties || []) : []).filter(p => p.aiFlag);
    document.getElementById("adminMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> MODERATION MONITORING</div><h1>Suspicious-Listing <span>Queue</span></h1><p>Automated screening flags anomalies; human administrators make final decisions.</p></div></section>
      <div class="list-stack">
        ${flagged.length ? flagged.map(p => `
          <div class="row-item">
            <div>
              <strong>${esc(p.title)}</strong> (${money(p.price, p.currency)}/mo · ${esc(p.suburb)})
              <div style="font-size:11px;color:var(--red);margin-top:3px">⚠ ${esc(p.aiFlag)}</div>
            </div>
            <div style="display:flex;gap:6px">
              <button class="btn-sm primary" data-clear-flag="${p.id}" type="button">Dismiss Flag</button>
              <button class="btn-sm danger" data-prop-mod="${p.id}:Suspended" type="button">Suspend Listing</button>
            </div>
          </div>`).join("") : `<div class="empty-state"><h3>Zero anomalies pending</h3></div>`}
      </div>
    `;
  }

  async function renderViewings() {
    const res = await S.api("/viewings");
    const list = res.ok ? (res.viewings || []) : [];
    document.getElementById("adminMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> VIEWING OVERSIGHT</div><h1>Platform Viewing <span>Activity</span></h1></div></section>
      <div class="card"><div class="table-wrap"><table><thead><tr><th>Property</th><th>Tenant</th><th>Landlord</th><th>Date &amp; Time</th><th>Status</th><th>Outcome</th></tr></thead><tbody>
        ${list.map(v => `<tr><td><strong>${esc(v.propertyTitle)}</strong></td><td>${esc(v.tenantName)}</td><td>${esc(v.landlordName)}</td><td>${esc(v.date)} ${esc(v.time)}</td><td><span class="pill blue">${esc(v.status)}</span></td><td>${esc(v.outcome || "—")}</td></tr>`).join("")}
      </tbody></table></div></div>
    `;
  }

  async function renderAudit() {
    const res = await S.api("/admin/audit-logs");
    const logs = res.ok ? (res.auditLogs || []) : [];
    document.getElementById("adminMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> AUDIT LOGS (IMMUTABLE)</div><h1>Security &amp; <span>Admin Audit Trail</span></h1><p>Database-backed records of administrative actions and security events.</p></div></section>
      <div class="card"><div class="table-wrap"><table><thead><tr><th>Timestamp</th><th>Actor</th><th>Action</th><th>Target</th><th>IP</th></tr></thead><tbody>
        ${logs.map(l => `<tr><td>${esc(l.time)}</td><td><strong>${esc(l.actor)}</strong></td><td><span class="pill dark">${esc(l.action)}</span></td><td>${esc(l.target)}</td><td>${esc(l.ip || "")}</td></tr>`).join("")}
      </tbody></table></div></div>
    `;
  }

  async function renderSettings() {
    const [setRes, orgRes] = await Promise.all([S.api("/admin/settings"), S.api("/organisations")]);
    const s = setRes.ok ? setRes.settings : {};
    const orgs = orgRes.ok ? (orgRes.organisations || []) : [];
    document.getElementById("adminMain").innerHTML = `
      <section class="page-heading"><div><div class="eyebrow"><span class="eyebrow-dot"></span> ROLES, ORGANISATIONS &amp; SETTINGS</div><h1>Governance &amp; <span>System Configuration</span></h1></div></section>
      <div class="card">
        <h3>System &amp; Availability Confirmation Policy</h3>
        <form id="sysForm" class="form-grid">
          <div class="field full">
            <label class="check-pill" style="margin-bottom:6px"><input id="sAi" type="checkbox" ${s.aiModerationEnabled ? "checked" : ""}> Enable Automated Suspicious-Listing Screening</label>
            <label class="check-pill"><input id="sVer" type="checkbox" ${s.requireAdminVerificationForBadge ? "checked" : ""}> Require Admin Approval for Verified Badge</label>
          </div>
          <div class="field"><label>AVAILABILITY CONFIRMATION PERIOD (DAYS)</label><input id="sConfDays" type="number" min="1" max="90" value="${s.confirmationDays ?? 14}"></div>
          <div class="field"><label>EXPIRY GRACE PERIOD (DAYS)</label><input id="sGraceDays" type="number" min="0" max="60" value="${s.graceDays ?? 7}"></div>
          <div class="field"><label>VERIFICATION DOC RETENTION (DAYS)</label><input id="sRetDays" type="number" min="7" max="365" value="${s.documentRetentionDays ?? 90}"></div>
          <div class="field"><label>MAXIMUM ALLOWED VIEWING FEE (USD)</label><input id="sFee" type="number" value="${s.viewingFeeCapUsd ?? 0}" readonly></div>
          <div class="field full"><button class="btn btn-primary" type="submit">Save Configuration</button></div>
        </form>
      </div>
      <div class="card">
        <h3>Registered Organisations (Multi-Org Support)</h3>
        <div class="table-wrap"><table><thead><tr><th>Organisation</th><th>Slug</th><th>Staff</th><th>Properties</th><th>Status</th></tr></thead><tbody>
          ${orgs.map(o => `<tr><td><strong>${esc(o.name)}</strong></td><td>${esc(o.slug)}</td><td>${o.staff_count ?? 0}</td><td>${o.properties_count ?? 0}</td><td><span class="pill green">${esc(o.status)}</span></td></tr>`).join("")}
        </tbody></table></div>
      </div>
    `;
    document.getElementById("sysForm").addEventListener("submit", async e => {
      e.preventDefault();
      const upd = await S.api("/admin/settings", {
        method: "PUT",
        body: {
          aiModerationEnabled: document.getElementById("sAi").checked,
          requireAdminVerificationForBadge: document.getElementById("sVer").checked,
          confirmationDays: Number(document.getElementById("sConfDays").value),
          graceDays: Number(document.getElementById("sGraceDays").value),
          documentRetentionDays: Number(document.getElementById("sRetDays").value)
        }
      });
      S.showToast(upd.ok ? "System settings saved and logged." : (upd.error || "Save failed."));
    });
  }

  function navigate(sec) {
    activeSec = sec;
    document.querySelectorAll("[data-sec]").forEach(b => b.classList.toggle("active", b.dataset.sec === sec));
    document.getElementById("sidebar").classList.remove("open");
    document.getElementById("crumbText").textContent = sec.charAt(0).toUpperCase() + sec.slice(1);
    if (sec === "dashboard") renderDashboard();
    else if (sec === "users") renderUsers();
    else if (sec === "landlords") renderLandlords();
    else if (sec === "properties") renderProperties();
    else if (sec === "reports") renderReports();
    else if (sec === "ai") renderAI();
    else if (sec === "viewings") renderViewings();
    else if (sec === "audit") renderAudit();
    else if (sec === "settings") renderSettings();
  }

  document.querySelectorAll("[data-sec]").forEach(btn => btn.addEventListener("click", () => navigate(btn.dataset.sec)));
  document.getElementById("mobileMenu").addEventListener("click", () => document.getElementById("sidebar").classList.toggle("open"));
  document.getElementById("logoutBtn").addEventListener("click", () => S.logout("../index.html"));

  document.getElementById("adminMain").addEventListener("click", async e => {
    const ut = e.target.closest("[data-user-toggle]");
    if (ut) {
      const [uid, nextStatus] = ut.dataset.userToggle.split(":");
      const res = await S.api(`/admin/users/${Number(uid)}/status`, { method: "POST", body: { status: nextStatus } });
      if (!res.ok) return S.showToast(res.error || "Update failed.");
      await refreshBadges();
      renderUsers();
      S.showToast(`Account marked ${nextStatus}.`);
      return;
    }

    const lv = e.target.closest("[data-lan-ver]");
    if (lv) {
      const [uid, st] = lv.dataset.lanVer.split(":");
      const res = await S.api(`/admin/landlords/${Number(uid)}/verify`, { method: "POST", body: { status: st } });
      if (!res.ok) return S.showToast(res.error || "Verification update failed.");
      await refreshBadges();
      renderLandlords();
      S.showToast(`Landlord ${st}.`);
      return;
    }

    const pm = e.target.closest("[data-prop-mod]");
    if (pm) {
      const [pidStr, st] = pm.dataset.propMod.split(":");
      let reason = "";
      if (st === "Rejected" || st === "Suspended") {
        reason = window.prompt(`Enter reason for marking listing as ${st}:`, st === "Rejected" ? "Please upload valid proof of ownership/authority." : "Suspended pending fraud investigation.") || "";
      }
      const res = await S.api(`/admin/properties/${Number(pidStr)}/moderate`, { method: "POST", body: { status: st, reason } });
      if (!res.ok) return S.showToast(res.error || "Moderation failed.");
      await refreshBadges();
      navigate(activeSec);
      S.showToast(`Property updated -> ${st}`);
      return;
    }

    const rr = e.target.closest("[data-rep-res]");
    if (rr) {
      const res = await S.api(`/admin/reports/${Number(rr.dataset.repRes)}/resolve`, { method: "POST", body: { status: "Resolved" } });
      if (!res.ok) return S.showToast(res.error || "Could not resolve report.");
      await refreshBadges();
      renderReports();
      S.showToast("Report resolved.");
      return;
    }

    const cf = e.target.closest("[data-clear-flag]");
    if (cf) {
      const res = await S.api(`/admin/properties/${Number(cf.dataset.clearFlag)}/dismiss-flag`, { method: "POST", body: {} });
      if (!res.ok) return S.showToast(res.error || "Could not dismiss flag.");
      await refreshBadges();
      renderAI();
      S.showToast("Flag dismissed.");
    }
  });

  await refreshBadges();
  navigate("dashboard");
})();
