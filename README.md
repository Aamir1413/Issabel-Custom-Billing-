# Trunk Billing API (Issabel / Asterisk CDR)

A standalone PHP API that calculates **trunk-wise inbound and outbound call counts, billed minutes, and total billing amounts** directly from `asteriskcdrdb.cdr`.

> **Note:** Currently tested locally on VMware (Issabel 5 / Asterisk 18 / PHP 7.4) using dummy CDR records. Ready to adapt for live SIP/PJSIP/IAX2 trunks.

---

## Features

- **API Key Authentication** via `X-API-Key` header (or `api_key` query parameter).
- **Single, Multi-Trunk & All-Trunks Support** using comma-separated trunk names.
- **Inbound vs. Outbound Detection** based on `channel` and `dstchannel`.
- **Answered Calls Only** (`disposition = 'ANSWERED'`) to exclude failed/missed calls from billing.
- **Flexible Minute Rounding**:
  - `ceil` — Telecom-style per-minute ceiling (e.g., `61s = 2 min`).
  - `exact` — Exact decimal minutes (`billsec / 60`).
- **Dual Modes**:
  - `action=summary` — Aggregated `by_trunk` breakdown and `grand_total`.
  - `action=cdr` — Paginated call-by-call records with `matched_trunk`, `direction`, and `billed_minutes`.

---

## Project Structure

```text
.
├── trunk_billing_api.php                      # Main billing API endpoint
├── Trunk_Billing_API.postman_collection.json  # Ready-to-import Postman collection
└── README.md
