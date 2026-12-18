(function () {
  const S = window.RentLinkStore;

  let mode = "signin";
  let regRole = "tenant";

  const tabSignIn = document.getElementById("tabSignIn");
  const tabRegister = document.getElementById("tabRegister");
  const panelSignIn = document.getElementById("panelSignIn");
  const panelRegister = document.getElementById("panelRegister");
  const authError = document.getElementById("authError");

  function showError(msg) {
    if (!msg) {
      authError.classList.add("hidden");
      authError.textContent = "";
      return;
    }
    authError.textContent = msg;
    authError.classList.remove("hidden");
  }

  function setMode(nextMode) {
    mode = nextMode;
    showError("");
    tabSignIn.classList.toggle("active", mode === "signin");
    tabRegister.classList.toggle("active", mode === "register");
    panelSignIn.classList.toggle("hidden", mode !== "signin");
    panelRegister.classList.toggle("hidden", mode !== "register");
  }

  function setRegRole(role) {
    regRole = role === "landlord" ? "landlord" : "tenant";
    document.querySelectorAll("[data-acc-type]").forEach(btn => {
      btn.classList.toggle("active", btn.dataset.accType === regRole);
    });
    const isLan = regRole === "landlord";
    document.getElementById("landlordBizWrap").classList.toggle("hidden", !isLan);
    document.getElementById("landlordTypeWrap").classList.toggle("hidden", !isLan);
    document.getElementById("regBiz").required = isLan;
    document.getElementById("regSubmitBtn").textContent = isLan
      ? "Create Landlord Account →"
      : "Create Tenant Account →";
  }

  tabSignIn.addEventListener("click", () => setMode("signin"));
  tabRegister.addEventListener("click", () => setMode("register"));
  document.getElementById("goToRegisterLink").addEventListener("click", e => {
    e.preventDefault();
    setMode("register");
  });
  document.getElementById("goToSignInLink").addEventListener("click", e => {
    e.preventDefault();
    setMode("signin");
  });

  document.querySelectorAll("[data-acc-type]").forEach(btn => {
    btn.addEventListener("click", () => setRegRole(btn.dataset.accType));
  });

  document.getElementById("loginForm").addEventListener("submit", async e => {
    e.preventDefault();
    showError("");
    const btn = e.target.querySelector('button[type="submit"]');
    const oldText = btn.textContent;
    btn.disabled = true;
    btn.textContent = "Signing in...";

    try {
      const email = document.getElementById("loginEmail").value.trim();
      const pass = document.getElementById("loginPass").value;
      const res = await S.login(email, pass);

      if (!res.ok) {
        showError(res.error || "Sign in failed.");
        return;
      }
      window.location.href = S.getPortalPath(res.user.role, true);
    } finally {
      btn.disabled = false;
      btn.textContent = oldText;
    }
  });

  document.getElementById("registerForm").addEventListener("submit", async e => {
    e.preventDefault();
    showError("");
    const btn = document.getElementById("regSubmitBtn");
    const oldText = btn.textContent;
    btn.disabled = true;
    btn.textContent = "Creating account...";

    try {
      const payload = {
        name: document.getElementById("regName").value.trim(),
        phone: document.getElementById("regPhone").value.trim(),
        email: document.getElementById("regEmail").value.trim(),
        password: document.getElementById("regPass").value
      };

      const res = regRole === "landlord"
        ? await S.registerLandlord({
            ...payload,
            businessName: document.getElementById("regBiz").value.trim(),
            ownerType: document.getElementById("regCap").value
          })
        : await S.registerTenant(payload);

      if (!res.ok) {
        showError(res.error || "Registration failed.");
        return;
      }
      window.location.href = S.getPortalPath(res.user.role, true);
    } finally {
      btn.disabled = false;
      btn.textContent = oldText;
    }
  });

  const params = new URLSearchParams(window.location.search);
  if (params.get("mode") === "register") setMode("register");
  if (params.get("type") === "landlord") {
    setMode("register");
    setRegRole("landlord");
  }
  const reason = params.get("reason");
  if (reason === "auth_required") showError("Please sign in to access that portal.");
  else if (reason === "suspended") showError("Your account has been suspended by an Administrator.");
})();
