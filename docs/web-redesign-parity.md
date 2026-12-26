# Web redesign: parity checklist

The tenant web app is being rebuilt in the mobile app's style (Home, Vouchers, Plans, Routers, More), behind a per-user **"Try the new look"** switch (account menu). Nothing is removed: every page below keeps working in both looks, and the classic look stays the default until sign-off (Phase 6).

How it works: `x-layouts.admin` (49 pages) and `x-layouts.client` (Client portal) pick a frame per user. `users.new_ui` on renders `x-layouts.app-shell`; off renders the classic frame. Pages don't need to change to appear in the new frame. Shared styling for the new frame is scoped under `.ui-v2` in `resources/css/app.css`.

Legend: **Rebuilt** = page has its own new-look layout. **Framed** = same page content inside the new frame and styling.

## Tabs

| Tab | Route(s) | Status |
|---|---|---|
| Home | `admin.dashboard` | Rebuilt (greeting and setup progress, stat tiles, needs attention, sales with 7-day bars, quick actions, routers, recent customers). Every classic section stays one tap away: "See the full dashboard" (`?view=full`). |
| Vouchers | `admin.vouchers.*` (batches, print) | Framed, with a Vouchers / Plans switch; Home quick action opens the create form (`?open=create`) |
| Plans | `admin.packages.*` | Framed, with a Vouchers / Plans switch; `?open=create` supported |
| Routers | `admin.routers.*` (list, wizard, detail and all its tabs), `admin.topology.*` | Framed, with a Routers / Topology switch |
| More | `admin.settings.index` | Rebuilt as the mobile More list (`AppShell::moreGroups()`): Money (Payments, Sales report, Wallet), Customers, then every Settings group, then Account (Profile, Passkeys) |

## Under More

| Section | Page | Route | Who | Status |
|---|---|---|---|---|
| Accounting | Transactions | `admin.payments.index` | admin, staff (payments) | Framed |
| Accounting | Sales report (+ CSV/PDF/Excel export) | `admin.reports.sales` | admin, staff (reports) | Framed |
| Accounting | Expenses, receipts | `admin.expenses.*` | admin, staff (expenses) | Framed |
| Accounting | Expense categories | `admin.expense-categories.*` | admin, staff (expenses) | Framed |
| Accounting | Downtime compensation | `admin.downtime-compensation.index` | admin | Framed |
| Customers | Hotspot access | `admin.subscriptions.index` | admin, staff (customers) | Framed |
| Customers | PPPoE subscribers | `admin.pppoe-subscribers.*` | admin, staff (pppoe) | Framed |
| Customers | POS devices | `admin.pos-devices.*` | admin, staff (pos) | Framed |
| Customers | Trusted Wi-Fi devices | `admin.trusted-wifi-devices.*` | admin, staff (routers) | Framed |
| Customers | Customer contacts (+ export) | `admin.customer-contacts.*` | admin, staff (customers) | Framed |
| Team & shops | Shops | `admin.shops.*` | admin | Framed |
| Team & shops | Users | `admin.users.*` | admin | Framed |
| Team & shops | Brand | `admin.brand.edit` | admin | Framed |
| Team & shops | Hotspot template | `admin.hotspot-template.index` | admin, staff (hotspot_template) | Framed |
| Team & shops | Content filter | `admin.content-filter.index` | admin, staff (content_filter) | Framed |
| Billing | Billing (platform subscription, plans, coupons) | `admin.billing.*` | all | Framed |
| Billing | Payment setup | `admin.payment-settings.*` | admin | Framed |
| Billing | Wallet | `admin.wallet.index` | admin | Framed |
| Reselling | Clients | `admin.clients.*` | admin | Framed |
| Account | Profile, 2FA, sessions | `admin.profile.edit` | all | Framed |
| Account | Passkeys | `admin.passkeys.index` | all | Framed |
| Account | Security activity | `admin.security-activity.index` | all | Framed |
| Other tools | Setup center | `admin.setup.index` | all | Framed |
| Platform (super admin) | Tenants | `admin.tenants.*` | super admin | Framed |
| Platform (super admin) | Wallet withdrawals | `admin.wallet-withdrawals.*` | super admin | Framed |
| Platform (super admin) | Client plans | `admin.client-billing-plans.*` | super admin | Framed |
| Platform (super admin) | Security policy | `admin.security.index` | super admin | Framed |
| Platform (super admin) | Tools (hotspot, PTP, PPPoE generators) | `admin.tools.*` | super admin | Framed |
| Platform (super admin) | Docs | `admin.docs.index` | super admin | Framed |
| Platform (super admin) | Router catalog | `admin.router-catalog.index` | super admin | Framed |
| Platform (super admin) | Testimonials | `admin.testimonials.index` | super admin | Framed |

Header (both looks): notification bell, light/dark/system, account menu (profile, passkeys, public page, sign out, look switch).

## Client portal (Phase 7)

| Tab | Route | Status |
|---|---|---|
| Home | `client.dashboard` | Framed |
| Vouchers | `client.vouchers.*` | Framed |
| Plans | `client.packages.*` | Framed |
| More (`client.more`, reachable even when lapsed): Reports, Branding, Billing, Support | `client.reports.index`, `client.branding.index`, `client.billing.*`, `client.support.index` | Rebuilt list; pages framed |

Automated checks: `tests/Feature/NewLookTest.php` opens every Home/More/tab page for a tenant admin and every Client page, in the new frame, and checks operators only get tabs they can open.

## Sign-off before Phase 6 (make it the default)

- [ ] Every row above opens and works in the new look, for a tenant admin, an operator and a super admin.
- [ ] Phone-width (bottom tabs) and laptop-width (side rail) both checked.
- [ ] Dark mode checked.
- [ ] Owner sign-off.
