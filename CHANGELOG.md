# Changelog

## 1.0.0 — 2026-12-28

First public release (MIT).

- Razorpay payments for WHMCS invoices with server-side verification before an invoice is marked paid.
- Amount check and duplicate protection, so a repeated callback never pays an invoice twice.
- Currency conversion support through WHMCS gateway settings where applicable.
- English result pages with redirect back to the client area.
- Gateway, Module and Activity logging for support and troubleshooting.
- WHMCS Apps & Integrations metadata (`whmcs.json`).
