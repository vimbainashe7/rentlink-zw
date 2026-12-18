(function (global) {
  // Automatically redirect file:// opens to the local PHP server so the backend API works seamlessly
  if (window.location.protocol === "file:") {
    const rawPath = window.location.pathname.replace(/\\/g, "/");
    const match = rawPath.match(/\/((?:tenant|landlord|admin)\/index\.html|index\.html|login\.html)$/i);
    const targetPath = match ? "/" + match[1] : "/index.html";
    window.location.replace("http://127.0.0.1:8000" + targetPath + window.location.search + window.location.hash);
    return;
  }

  let csrfToken = "";
  let cachedUser = null;

  function apiBase() {
    const p = window.location.pathname;
    if (p.includes("/tenant/") || p.includes("/landlord/") || p.includes("/admin/")) {
      return "../api";
    }
    return "api";
  }

  function mediaUrl(url) {
    if (!url) return "https://images.unsplash.com/photo-1600585154340-be6161a56a0c?w=900&auto=format&fit=crop";
    if (/^https?:\/\//i.test(url)) return url;
    const p = window.location.pathname;
    if (p.includes("/tenant/") || p.includes("/landlord/") || p.includes("/admin/")) {
      return "../" + url.replace(/^\/+/, "");
    }
    return url.replace(/^\/+/, "");
  }

  async function ensureCsrf() {
    if (csrfToken) return csrfToken;
    if (window.location.protocol === "file:") {
      throw new Error("Backend API requires the local PHP server. Open http://127.0.0.1:8000 instead of file://");
    }
    const res = await fetch(apiBase() + "/auth/csrf", { credentials: "same-origin" });
    const data = await res.json();
    if (data && data.csrfToken) csrfToken = data.csrfToken;
    return csrfToken;
  }

  async function api(path, options = {}) {
    if (window.location.protocol === "file:") {
      return {
        ok: false,
        status: 0,
        error: "You opened this page as a local file (file://). Please open http://127.0.0.1:8000 in your browser so the PHP backend can run."
      };
    }

    try {
      const method = (options.method || "GET").toUpperCase();
      const headers = Object.assign({}, options.headers || {});
      const isForm = options.body instanceof FormData;

      if (!isForm && options.body !== undefined && !headers["Content-Type"]) {
        headers["Content-Type"] = "application/json";
      }
      if (!["GET", "HEAD", "OPTIONS"].includes(method)) {
        await ensureCsrf();
        if (csrfToken) headers["X-CSRF-Token"] = csrfToken;
      }

      const res = await fetch(apiBase() + path, {
        method,
        headers,
        credentials: "same-origin",
        body: isForm ? options.body : (options.body !== undefined ? JSON.stringify(options.body) : undefined)
      });

      let data = {};
      try {
        data = await res.json();
      } catch (_) {
        data = { ok: false, error: `Server returned HTTP ${res.status}` };
      }
      if (data && data.csrfToken) csrfToken = data.csrfToken;
      if (!res.ok) {
        return { ok: false, status: res.status, error: data.error || `Request failed (${res.status})`, code: data.code };
      }
      return data;
    } catch (err) {
      return {
        ok: false,
        status: 0,
        error: "Cannot reach the RentLink backend server. Make sure the PHP server is running at http://127.0.0.1:8000."
      };
    }
  }

  async function fetchSession() {
    const res = await api("/auth/me");
    if (res.ok) {
      cachedUser = res.user || null;
      return cachedUser;
    }
    cachedUser = null;
    return null;
  }

  async function login(email, password) {
    const res = await api("/auth/login", { method: "POST", body: { email, password } });
    if (res.ok) cachedUser = res.user;
    return res;
  }

  async function registerTenant(payload) {
    const res = await api("/auth/register", { method: "POST", body: { ...payload, role: "tenant" } });
    if (res.ok) cachedUser = res.user;
    return res;
  }

  async function registerLandlord(payload) {
    const res = await api("/auth/register", { method: "POST", body: { ...payload, role: "landlord" } });
    if (res.ok) cachedUser = res.user;
    return res;
  }

  async function logout(redirectUrl) {
    await api("/auth/logout", { method: "POST" });
    cachedUser = null;
    csrfToken = "";
    if (redirectUrl) window.location.href = redirectUrl;
  }

  async function requireRole(expectedRole, loginUrl) {
    const user = await fetchSession();
    if (!user) {
      window.location.href = loginUrl + "?reason=auth_required";
      return null;
    }
    if (user.status === "Suspended") {
      await logout(loginUrl + "?reason=suspended");
      return null;
    }
    if (user.role !== expectedRole) {
      return { denied: true, user };
    }
    return { denied: false, user };
  }

  function esc(str) {
    return String(str ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  function money(n, currency = "USD") {
    const sym = currency === "ZiG" ? "ZiG " : (currency === "ZAR" ? "R " : "$");
    return sym + Number(n || 0).toLocaleString("en-US");
  }

  function showToast(message) {
    const toast = document.getElementById("toast");
    if (!toast) return;
    toast.textContent = message;
    toast.classList.add("show");
    clearTimeout(showToast.timer);
    showToast.timer = setTimeout(() => toast.classList.remove("show"), 2800);
  }

  function getPortalPath(role, fromRoot) {
    const prefix = fromRoot ? "" : "../";
    if (role === "tenant") return prefix + "tenant/index.html";
    if (role === "landlord") return prefix + "landlord/index.html";
    if (role === "admin") return prefix + "admin/index.html";
    return prefix + "index.html";
  }

  function renderConfidenceBlock(p) {
    const c = p.confidence;
    if (!c) return "";
    const statusPill = st => {
      if (st === "Verified") return `<span class="pill green">✓ Verified</span>`;
      if (st === "Rejected") return `<span class="pill red">Rejected</span>`;
      if (st === "Requires update") return `<span class="pill amber">Requires Update</span>`;
      if (st === "Pending review") return `<span class="pill amber">Pending Review</span>`;
      return `<span class="pill">Not Submitted</span>`;
    };
    return `
      <div class="mini-box" style="margin-top:12px">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px">
          <h4 style="margin:0">RentLink Property Confidence Profile</h4>
          <span class="pill ${c.verifiedChecksCount === c.totalChecksCount && !c.requiresReconfirmation ? "green" : "amber"}">${esc(c.summaryLabel)}</span>
        </div>
        ${c.requiresReconfirmation ? `<div class="banner warn" style="margin:6px 0 8px"><span>⚠ Availability reconfirmation overdue (last confirmed: ${esc(c.lastAvailabilityConfirmedAt ? c.lastAvailabilityConfirmedAt.slice(0, 10) : "Never")}).</span></div>` : ""}
        ${c.checks.map(ch => `<div class="cost-row"><span>${esc(ch.label)}</span>${statusPill(ch.status)}</div>`).join("")}
        <div class="cost-row" style="margin-top:6px;padding-top:6px;border-top:1px solid var(--line)">
          <span>Last Availability Confirmed:</span>
          <strong>${esc(c.lastAvailabilityConfirmedAt ? c.lastAvailabilityConfirmedAt.slice(0, 10) : "Not yet confirmed")}</strong>
        </div>
        <div class="cost-row">
          <span>Last Updated:</span>
          <strong>${esc(c.lastUpdatedAt ? String(c.lastUpdatedAt).slice(0, 10) : "—")}</strong>
        </div>
      </div>`;
  }

  global.RentLinkStore = {
    api,
    apiBase,
    mediaUrl,
    fetchSession,
    getSessionUser: () => cachedUser,
    login,
    registerTenant,
    registerLandlord,
    logout,
    requireRole,
    esc,
    money,
    showToast,
    getPortalPath,
    renderConfidenceBlock
  };
})(window);
