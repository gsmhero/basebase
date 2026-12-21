# Basebase ↔ Sysfera integration API — v1 (DRAFT)

Contract between **basebase.ru** and the **Warehouse Manager** component of Sysfera Platform installed on an Agent's partner site. Both sides are built against this document. Change it here first, then in code. Status: **Basebase side implemented** (sections 2–4 and 6, plus the outgoing webhooks of section 5). The partner-site endpoints of section 5 are for Sysfera to implement.

## 1. Actors

| Actor | What it is |
|---|---|
| **Agent** | A Basebase user (role `agent`) who runs a Sysfera Platform on their own domain. Has an `AGENT_KEY`. |
| **Partner site** | The Agent's Sysfera install (`https://shop.example.com`) with the Warehouse Manager component. |
| **Seller** | A user registered on the partner site. Has a *managed* Basebase account (a Supplier) created through this API. Belongs to the Agent (`users.agent_id`). |

## 2. Connecting an Agent

1. Warehouse Manager is installed → it generates `AGENT_KEY` (random, 16–80 chars `[A-Za-z0-9_-]`) and shows it to the admin.
2. The Agent enters `AGENT_KEY` + site address in Basebase → **Cabinet → Partner site**. Status becomes `pending`; the Basebase admin is notified.
3. The Basebase admin approves the agent (**Admin → Agents manager**). Basebase generates the per-agent **API secret** (48 hex chars).
4. The Agent sees **Agent ID**, **API address** and **API secret** in **Cabinet → Partner site → API access** (the secret can be regenerated; the old one stops working at once) and enters them in Warehouse Manager.
5. From then on every call is signed (section 3). The `AGENT_KEY` is only an identifier for the human linking step and is never used to sign.

*Planned (not built):* a challenge call `GET {site}/api/basebase/handshake?challenge=…` that proves the site really holds the key before approval.

## 3. Authentication of every request

Headers (both directions):

```
X-BB-Agent:      <agent id on Basebase>
X-BB-Timestamp:  <unix seconds>      reject if older than 5 minutes
X-BB-Signature:  hex(HMAC-SHA256(secret, timestamp + "\n" + METHOD + "\n" + path_with_query + "\n" + body))
```

HTTPS only. JSON bodies (UTF-8). Errors: `{ "error": "code", "message": "…" }` with a proper HTTP status.

## 4. Basebase API (called by the partner site) — base `https://www.basebase.ru/api/v1`

| Method & path | Purpose |
|---|---|
| `GET /ping` | Check credentials → `{ ok, agent_id, agency_fee, platform_commission, time }`. |
| `GET /categories` | `{ categories: [{ id, name, name_ru, children: [{ id, name, name_ru }] }] }`, only the categories buyers can choose, in their display order. `name` is English, `name_ru` Russian (may be null). An `id` never changes and is never reused. |
| `POST /sellers` | Create a managed seller account `{ email, name, shop_name, phone, external_id }` → `201 { seller_id, shop_slug, created: true }`. Linked to the calling Agent. Idempotent by `external_id` (`200 … created:false`). `409 email_taken` if the email already has a Basebase account. The seller receives an email with a "set password" link. |
| `GET /agent/wallet` | The Agent's own balance (Agency fee) and last transactions, read-only. |
| `GET /sellers/{seller_id}` | Seller summary + shop URL: `{ seller_id, email, name, shop_name, shop_url, embed_code }`. `embed_code` is the ready snippet for the seller's shop (an `<iframe>` + `embed.js`), the same one the seller cabinet shows; show it as is, never build it. |
| `PATCH /sellers/{seller_id}` | Rename the shop `{ shop_name }` → `200 { shop_name }`. The shop URL does not change. `409 name_taken` when another shop already has the name (case-insensitive), `422 validation` when empty. |
| `GET /sellers/{seller_id}/profile` | Payout profile: `{ payout_type, types: { self|company|personal: { label, section, fields: [{ id, label, type, required }] } }, values: { type: { "27": "…" } }, missing_required, shop_name }`. Lets an agent site render and prefill the same form as the Basebase cabinet. |
| `PUT /sellers/{seller_id}/profile` | Payout profile `{ payout_type: "self"\|"company"\|"personal", fields: { "27": "Иванов", … } }` (field ids from `database/profile-fields.csv`) → `{ payout_type, missing_required: [labels] }`. Needed before the first withdrawal. |
| `PUT /sellers/{seller_id}/products/{external_id}` | Create/update a product (see 4.1). Idempotent. |
| `DELETE /sellers/{seller_id}/products/{external_id}` | Hide the product (status `draft`). |
| `PATCH /sellers/{seller_id}/products/{external_id}/stock` | `{ stock }` or per-variant `{ variants: [{name, stock, price?}] }`. |
| `GET /sellers/{seller_id}/orders?since_id=…&status=…&limit=…` | Order items of this seller in ascending `item_id` order (see 4.2); poll with the last `item_id` you saw. Max 200. |
| `PATCH /sellers/{seller_id}/orders/{item_id}` | Change item status `{ status }` (`prepare`, `shipped`, `delivered`, …). |
| `GET /sellers/{seller_id}/wallet` | `{ balance, transactions: [...] }`. |
| `POST /sellers/{seller_id}/wallet/withdraw` | `{ amount }` — uses the seller's saved payout profile; same rules as the cabinet. Result `{ status, message, balance }`: `200 sent`; `202 review` (unknown payment error, admin will check); `422` with `profile_incomplete`, `too_small` (min 100 ₽), `insufficient`, `failed`. |
| `GET /sellers/{seller_id}/messages?since_id=…&limit=…` | Messages in and out `{ id, direction: in\|out, peer_user_id, peer_name, product_id, body, image, created_at }` (`image` is the full address of an attached picture or `null`; `body` may then be empty). |
| `POST /sellers/{seller_id}/messages` | Reply `{ to_user_id, body, image_base64?, image_name? }` (acts under the seller's shop name). `image_base64` is one JPG, PNG, WebP or GIF picture up to 5 MB, base64-encoded (the request body limit is 8 MB for this endpoint, 2 MB elsewhere); `body` may then be empty. `422` `bad_image` when it is not such a picture. |

### 4.1 Product payload

Category: send `category_id` (from `GET /categories`) and, for older servers, `category` (a name, either language; former names still match). An id whose category was deleted follows its products to the new one. If neither matches, or both are left out, an existing product **keeps its category**, a new one has none, and the response has `category_unknown: true` when something was sent. Every product response carries the resulting `category_id`.

```json
{
  "title": "…", "description": "…", "category": "Kitchen",
  "price": 2450.00,          // Public Price: what the customer pays
  "promo_price": 1800.00,    // Selling Price: what the seller receives (Profit = price − promo_price)
  "goodwill_pct": 5,         // % of the Profit that goes to the seller's Invest VIP Wallet (0–100, default 0)
  "support_pct": 3,          // % of the Profit that goes to the Support user (0–100, default 0)
  "support_user_id": "12@sysfera.vaibcode.ru",   // Sysfera user id (number@site; a bare number means a user of the seller's own site); required when support_pct > 0
  "support_title": "Village school", "support_description": "What the support is for",   // shown to buyers on the product page; required when support_pct > 0
  "stock": 12,
  "variants": [{ "name": "Blue / M", "stock": 4, "price": 2450.00 }],
  "images": ["https://…/1.jpg"],
  "fields": { "Material": "Ceramic", "Volume": "350 ml" },   // custom fields → shown as specs on the product page
  "sku": "WM-0042"
}
```

Names: `price` is the **Public Price**, `promo_price` the **Selling Price**; `0` or a value not below the price means "no Selling Price" (the seller then keeps the whole margin minus the commissions, as before). The product JSON returned by the API carries the same six extra fields. Validation (`422 validation`): `goodwill_pct` and `support_pct` between 0 and 100; Platform % + Goodwill % + Support % ≤ 100; with `support_pct > 0` the three `support_*` fields are required and the Support user must not be empty. Sending none of the new fields keeps what the product has.

Custom fields are stored as `products.specs` (ordered key/value list). Any new key is allowed; Basebase shows them as-is.

### 4.2 Order payload (per item)

```json
{ "order_id": 1055, "item_id": 8841, "status": "pending", "created_at": "…",
  "customer": { "name": "…", "phone": "…", "address": "…", "delivery": "CDEK", "notes": "…" },
  "product": { "external_id": "WM-0042", "title": "…", "variant": "Blue / M" },
  "qty": 2, "price": 2450.00, "seller_receives": 4425.00 }
```

### 4.3 Blog and sets

| Method & path | Purpose |
|---|---|
| `GET /sellers/{seller_id}/posts` | All posts of the shop, drafts too → `{ posts: [{ post_id, external_id, title, body, status, products: [{ product_id }], cover_url, url, created_at, updated_at }], complete }`. At most 500; `complete: false` when the list is cut. |
| `POST /sellers/{seller_id}/posts` | Create `{ external_id, title, body, status, products: [ids], cover_url }` → `201 { post_id, url, updated_at }`. Idempotent by `external_id` (`200`). |
| `PUT /sellers/{seller_id}/posts/{post_id}` | Same body; fields not sent are kept, `remove_cover: true` removes the cover. `404 Post not found.` |
| `DELETE /sellers/{seller_id}/posts/{post_id}` | Delete → `{}`. |
| `GET /sellers/{seller_id}/sets` | `{ sets: [{ set_id, title, items, sum, url }] }`. |

`title` ≤ 255, `body` ≤ 20000. Only the shop's own or collected active products are attached; attached sets and groups are never changed. The cover is downloaded when its `https` address changes.

## 5. Partner-site API (called by Basebase) — base `{site}/api/basebase`

| Method & path | Purpose |
|---|---|
| `POST /webhook` | Basebase pushes `{ event_id, event, created_at, data }`. Signed like section 3 (verify it!). Reply `2xx` to acknowledge; otherwise Basebase retries after 2, 4, 8 … minutes, up to 8 attempts. The receiver must be idempotent by `event_id`. Delivery is best-effort — poll `/orders` and `/messages` as a fallback. |
| `GET /handshake` | Planned, see section 2. |

Events (`data` always contains `seller_id`):

| `event` | `data` |
|---|---|
| `order.created` | `order_id, item_id, title, external_id, variant, qty, price, seller_receives, customer{name,phone,address,delivery,notes}` |
| `order.status_changed` | `order_id, item_id, status, previous` |
| `message.received` | `from_user_id, from_name, body, product_id, image` |
| `wallet.credited` | `amount, type, note, balance` |

### 5.1 Messages in both directions (Sysfera Messenger)

A buyer's message to a seller raises `message.received` (`seller_id` is the seller's Basebase user). The event is only a nudge: the partner site then reads the new messages with `GET /sellers/{seller_id}/messages?since_id=<last id it handled>` (it keeps that number itself), so a lost or late event never loses a message, and it may also read them on its own schedule. It shows each incoming message (`direction: in`) in its own messenger as a conversation with the sender, identified as `bb<from_user_id>` (for example `bb12`), with `from_name` as the name and a link to the product when `product_id` is set. The seller's answer in that conversation is sent back with `POST /sellers/{seller_id}/messages { to_user_id: <from_user_id>, body }`, so the buyer reads it in the Basebase messenger like any other message. Replies sent to a buyer who no longer exists (`422`) are dropped; any other error is retried. Pictures travel both ways: an incoming message's `image` address is downloaded by the partner site and shown in its messenger as an attached picture (not as a link), and a picture the seller attaches there is sent back with `image_base64`. Messages the seller writes inside Basebase are not copied to the partner site.

## 6. Commission (implemented)

All percentages are of the **Profit = Public Price − Selling Price** (the "margin") per unit.

* `platform total = Profit × Platform commission %` (global setting, default 10%).
* `goodwill = Profit × Goodwill %`, `support = Profit × Support %` (set per product, default 0). Platform % + Goodwill % + Support % never exceed 100.
* The rest of the Profit (`Profit − platform total − goodwill − support`) goes as before: to the Blogger when a blogger sold the product, otherwise to the seller.
* With an Agent: `agency fee = Profit × Agency fee %`, capped at the platform total. It is **part of** the platform total (never added on top): `Basebase part = platform total − agency fee`.
* The seller's net per item is `price × qty − platform total − blogger − goodwill − support`; it equals the Selling Price × qty plus the unclaimed rest of the Profit. `seller_receives` in the order payload is this net.
* Wallet legs on `Delivered` (refs `oi{id}:s` seller, `:r` blogger, `:g` agent, `:a` Basebase, `:w` goodwill, `:u` support). `Returned` reverses all of them.
* **Sellers linked to Sysfera** (managed sellers of an active Agent) when the hub is configured (section 7): the seller leg, the goodwill leg and the support leg are **not** credited to the Basebase wallet; they are sent to the Sysfera hub wallets instead (seller → VIP Wallet, goodwill → seller's Invest VIP Wallet, support → the Support user's VIP Wallet). Blogger, agent and Basebase legs stay in Basebase. Other sellers are unchanged. Without a hub configuration everything stays in Basebase wallets.
* **Temporary testing mode** (off by default; Basebase administrator): while on, a change to `shipped` makes the same wallet legs as `delivered` (notes start with `[test]`) and the order can become `done`. The item status stays `shipped`; a later `delivered` does not credit again.

## 7. Hub wallets (Basebase calls the Sysfera hub)

Used only when the Basebase administrator has set the hub address and the shared secret (Users manager → Sysfera hub). Base `https://core.sysfera.ru` (the hub's own address).

`POST /api/wallets/credit` with the same signing as section 3 but the secret is the **hub key** (created by a hub administrator in Sysfera Wallets → Administration → Basebase key) and the header `X-BB-Hub: basebase`. Body:

```json
{ "legs": [ { "ref": "oi8841:s", "sid": "12@sysfera.vaibcode.ru", "wallet": "vip", "cents": 180000, "note": "Sale: Mug" } ] }
```

`wallet` is `vip` or `invest`; `cents` is in kopecks (1 VIP = 1 ₽); a negative amount takes the money back (a return). Answer `200 { results: [ { ref, status } ] }` with `status` `ok`, `duplicate` (the same `ref` was made before, nothing changed) or an error key (`no_user`, `funds`, `bad_wallet`, `bad_amount`). Idempotent by `ref`; the timestamp must be within 5 minutes. Basebase keeps unsent legs in an outbox and retries them (back-off up to 8 attempts, then `failed`, shown to the administrator). The hub accepts a user id as `number@site` with or without `www.`.

## 8. Open points (to decide before building the API)

1. Rate limits and maximum payload sizes.
2. ~~Managed sellers' login~~ — decided: they get a "set password" email link and can use basebase.ru directly.
3. ~~Images~~ — decided: pushed as `https` URLs; Basebase downloads and stores them (≤ 5 MB each, max 8, re-downloaded only when the URL list changes).
4. ~~Orders~~ — decided: webhooks plus polling fallback.
5. Versioning: `/api/v1`, breaking changes only in `/api/v2`; Basebase supports the previous major for 12 months.

## Roles and privacy
* **Sysfera Admin** — administrator of the main Sysfera site (core.sysfera.ru) and of Basebase.
* **Agent** — administrator of a Sysfera Core installed on its own domain (the "partner site").
* **User** — anyone registered on a partner site.

Rules: an Agent manages its users (suspend/activate the shop, release) but does **not** see their orders or products in Basebase. The Agent's Dashboard shows only two totals: *Product total* and *Agent's total profit* (Agency fee). Every administrator (Sysfera Admin, Agent) can post and manage their own products. A User can move to another connected site in *Settings → Partner site* (products and balance stay with the account; enter the Seller ID on the new site under Basebase → Connection). Orders already placed keep the Agency fee of the site they were made on. The API (`/sellers/{id}/orders`) is what the user's own connector uses to deliver orders to the warehouse, as before.
