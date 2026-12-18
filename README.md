# RentLink ZW — Verified Property Discovery & Leasing Engagement Platform

**Tagline:** *Verified property discovery. Direct connections. Smarter leasing.*  
**Target Pilot:** Mashonaland Holdings Limited, Zimbabwe (designed as a multi-organisation platform).

RentLink ZW complements existing property-management systems by focusing on the pre-lease discovery, verification, enquiry, and viewing-coordination journey—helping prospective tenants make informed decisions before travelling while giving property teams measurable leasing performance insights.

---

## Architecture

- **Frontend (Preserved Approved UI):**
  - `index.html` — Public property discovery, interactive Harare map (Leaflet + CARTO Voyager tiles), Smart Match, and property preview modal with 6-dimension Property Confidence Profile.
  - `login.html` — Unified Sign In and Tenant/Landlord registration (Admin self-registration is blocked server-side).
  - `tenant/index.html` — Tenant Portal (Overview, Find Properties + Residential/Commercial filters + Map, Saved Shortlist, Direct Enquiries/Messages, Viewing Appointments, Applications, Notifications, Profile & Passport, Settings, Support).
  - `landlord/index.html` — Landlord & Organisation Staff Portal (Dashboard with live 7-day DB views, My Properties + Confirm Availability + Rented/Paused controls, 8-step Add Property wizard with file upload & Listing Assistant, Verification, Direct Messages, Viewing Management + Outcomes, Applications, Portfolio Analytics & Funnel).
  - `admin/index.html` — Administrator Portal (Dashboard, User Management & Suspension, Landlord Verification, Property Moderation & Confidence Dimensions, Reports & Complaints, Moderation Queue, Viewing Oversight, Immutable Audit Logs, System Settings & Multi-Organisation overview).
- **Backend (`api/`):** PHP 8.2 REST API with prepared statements (PDO), `password_hash`/`password_verify` (bcrypt), HTTP-only session cookies with idle expiration, CSRF protection, rate limiting, server-side RBAC, organisation isolation, secure file uploads (`finfo` MIME checks + randomized names + restricted private verification documents), and immutable audit logging.
- **Database (`database/`):** 27-table relational schema with foreign keys, indexes, and timestamps:
  - `database/schema.mysql.sql` — Production MySQL (InnoDB, `utf8mb4`) for XAMPP / cPanel.
  - `database/schema.sqlite.sql` — Mirror SQLite schema for zero-config local execution when MySQL is not running.
  - `database/setup.php` — Idempotent migration and demo-data seeder.

---

## Quick Start (Local Development)

1. **Copy environment template (optional):**
   ```powershell
   Copy-Item .env.example .env
   ```
   - To use **XAMPP / MySQL**: start MySQL in XAMPP Control Panel and keep `DB_DRIVER=mysql` in `.env`.
   - To run **immediately without starting MySQL**: set `DB_DRIVER=sqlite` (or leave `.env` absent so `auto` falls back to SQLite at `storage/data/rentlink_zw.sqlite`).

2. **Initialize database & seed demo data:**
   ```powershell
   php database/setup.php
   ```
   *(To reset demo data cleanly: `php database/setup.php --reset-demo`)*

3. **Start the local PHP server:**
   ```powershell
   php -S 127.0.0.1:8000 router.php
   ```

4. Open **http://127.0.0.1:8000** in your browser.

---

## cPanel / Apache Deployment

1. Upload the project files to `public_html` (or a subdomain document root).
2. Create a MySQL database and user in cPanel, then import `database/schema.mysql.sql` via phpMyAdmin (or run `php database/setup.php` over SSH).
3. Create `.env` in the project root from `.env.example`:
   - Set `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true` (under HTTPS), `DB_DRIVER=mysql`, and your cPanel MySQL credentials.
4. Ensure `storage/uploads/properties/` and `storage/uploads/private_docs/` are writable (`755`).
5. `.htaccess` automatically blocks direct web access to `.env`, `database/`, `tests/`, `storage/data/`, and `storage/uploads/private_docs/`, and routes `/api/*` to `api/index.php`.

---

## Demo Credentials (Local Testing Only)

| Role | Email | Password |
|---|---|---|
| **Tenant** | `tenant@rentlink.co.zw` | `Tenant@123` |
| **Landlord (Mashonaland Holdings Staff)** | `mh@mashhold.co.zw` | `MashHold@123` |
| **Landlord (Private Owner)** | `landlord@rentlink.co.zw` | `Landlord@123` |
| **Administrator** *(cannot self-register)* | `admin@rentlink.co.zw` | `Admin@123` |

### Live Demonstration Flow
1. Sign in as **Tenant** (`tenant@rentlink.co.zw`).
2. Search or run Smart Match (e.g., `"2 bed in Avondale under $450 with borehole"`).
3. Inspect a listing to review photos, utility scorecard, and the **6-dimension RentLink Property Confidence Profile**.
4. Send a direct enquiry (creates a database record with a unique `ENQ-` reference).
5. Sign in as **Mashonaland Holdings Staff** (`mh@mashhold.co.zw`) and reply to the enquiry.
6. As **Tenant**, request a `$0`-fee viewing appointment.
7. As **Staff**, confirm the viewing (conflicting slots are automatically blocked) and mark it completed.
8. Sign in as **Admin** (`admin@rentlink.co.zw`) to review pending listings, verify/reject with reasons, and inspect the immutable Audit Logs and live Analytics.

---

## REST API Endpoints

| Group | Endpoints |
|---|---|
| **Health** | `GET /api/health` |
| **Auth** | `GET /api/auth/csrf`, `GET /api/auth/me`, `POST /api/auth/login`, `POST /api/auth/register`, `POST /api/auth/logout`, `PUT /api/auth/profile`, `PUT /api/auth/password` |
| **Properties** | `GET /api/properties`, `GET /api/properties/{id}`, `POST /api/properties`, `PUT /api/properties/{id}`, `POST /api/properties/{id}/confirm-availability` |
| **Discovery** | `GET /api/favourites`, `POST /api/favourites/{id}`, `GET /api/search-history`, `POST /api/ai/match`, `POST /api/ai/listing-assistant` |
| **Enquiries** | `GET /api/enquiries`, `POST /api/enquiries`, `POST /api/enquiries/{id}/messages`, `PUT /api/enquiries/{id}/status` |
| **Viewings** | `GET /api/viewings`, `POST /api/viewings`, `PUT /api/viewings/{id}` |
| **Applications** | `GET /api/applications`, `POST /api/applications`, `PUT /api/applications/{id}` |
| **Uploads** | `POST /api/uploads/media`, `POST /api/uploads/evidence`, `GET /api/uploads/evidence/{id}` |
| **Notifications** | `GET /api/notifications`, `POST /api/notifications/read-all` |
| **Reports** | `POST /api/reports`, `GET /api/admin/reports`, `POST /api/admin/reports/{id}/resolve` |
| **Analytics** | `GET /api/analytics/landlord?days=30`, `GET /api/analytics/admin?days=30` |
| **Admin & Orgs** | `GET /api/admin/users`, `POST /api/admin/users/{id}/status`, `POST /api/admin/landlords/{id}/verify`, `POST /api/admin/properties/{id}/moderate`, `POST /api/admin/properties/{id}/dimension`, `POST /api/admin/properties/{id}/dismiss-flag`, `GET /api/admin/audit-logs`, `GET /api/admin/settings`, `PUT /api/admin/settings`, `GET /api/organisations`, `POST /api/organisations`, `GET /api/organisations/{id}/staff`, `POST /api/organisations/{id}/staff` |

---

## Automated Testing

Run the end-to-end API & security test suite (40 assertions covering auth, RBAC, multi-org isolation, CSRF, SQLi, MIME upload validation, private document protection, confidence checks, viewings conflict prevention, rented exclusion, analytics, and audit logs):

```powershell
# Start server in one terminal:
php -S 127.0.0.1:8000 router.php

# Run tests in another terminal:
php tests/api_test.php http://127.0.0.1:8000
```

---

## Security Checklist & Known Limitations

- **Implemented:** Bcrypt password hashing, HTTP-only SameSite session cookies with idle expiry, CSRF tokens, PDO prepared statements, server-side RBAC, organisation isolation, `finfo` MIME validation, randomized filenames, private verification evidence with retention dates (`ZW-CDPA` aligned), rate limiting, and immutable audit logs.
- **Optional External Services (Safe Fallbacks Built In):**
  - **AI Matching:** Defaults to the deterministic **Rule-Based Database Matching Engine** (clearly labelled in the UI). To enable external OpenAI criteria parsing, set `AI_PROVIDER=openai` and `AI_API_KEY` in `.env` (never exposed to frontend JS).
  - **Email / SMS:** In-app notifications are fully database-backed; external SMTP/SMS gateway hooks can be added when production credentials are configured.
