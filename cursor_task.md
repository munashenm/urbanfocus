# Cursor task: Urban Focus AI-search visibility fixes

**For:** Cyber Developers (website / production)  
**Site:** https://www.urbanfocus.co.za  
**Requested by:** Urban Focus Marketing, 22 November 2026  
**Source audit:** `/workspace/urbanfocus/ai_search/audit.md` (read-only review of the live site the same day)

## How to use this task

This is a brief for a Cursor / engineering pass on the Urban Focus website. Do **not** invent data. Do **not** add `aggregateRating`, reviews, star ratings, stock figures, prices, discount percentages, VAT numbers or a legal entity name that is not confirmed. If a value is marked **confirm with Munashe**, leave a clearly named placeholder and do not ship a guess.

Production deploys follow Cyber Developers’ normal release process. Do not push these changes straight to production without that process and Munashe’s approval.

Work through items in priority order (P0, then P1, then P2).

---

## Context (what is already good)

The site is largely server-rendered (important: AI crawlers mostly do not run JavaScript). `robots.txt` already allows the major AI crawlers. `/llms.txt` already exists. About, Contact, FAQ, Shipping & Returns, Returns and Warranty already exist and are indexable. Product pages already emit `Product` + `Offer` in ZAR with availability. No fabricated ratings were found — keep it that way.

The gaps are: HTTP-on-port-80 returns 500, JSON-LD errors (especially telephone and legalName), a SearchAction URL blocked by robots, `/black-friday` missing from the sitemap and almost without schema, mid-word meta description truncation, a few 404s, and Bing visibility (Webmaster Tools submission is a marketing/ops step, but the HTTP 500 and sitemap gaps are engineering).

---

## P0 — Do first

### P0.1 Fix HTTP → HTTPS redirects

`http://urbanfocus.co.za/` and `http://www.urbanfocus.co.za/` currently return **500 Internal Server Error** (Pingora) with no `Location` header. `https://urbanfocus.co.za/` already 301s to `https://www.urbanfocus.co.za/`.

**Required:** all HTTP (port 80) requests to both the apex and `www` must 301 to the matching path on `https://www.urbanfocus.co.za/`. Do not leave a 500 on port 80.

### P0.2 Fix Organization / LocalBusiness telephone; stop asserting an unconfirmed legal name

Every JSON-LD `Organization` / `LocalBusiness` block currently has:

```json
"legalName": "Urban Focus",
"telephone": "+0875501813"
```

**Required changes, on the shared Organization (and LocalBusiness) builder so every page is fixed:**

- Set `"telephone": "+27875501813"` (E.164 of the published number 087 550 1813). Use the same value on `contactPoint.telephone`.
- Remove `legalName`, or set it only when Munashe supplies the registered entity name. Until then do **not** output `"legalName": "Urban Focus"`.
- Leave `"name": "Urban Focus"`. That is the trading name and is correct.

Also correct the About page visible field that currently says “Legal name: Urban Focus”, or relabel it as the trading name, until the registered name is confirmed.

### P0.3 Add `/black-friday` to the pages sitemap and give it proper schema

`https://www.urbanfocus.co.za/black-friday` is live, canonical, `index,follow`, and server-rendered, but it is **not** in `sitemap-pages.xml`. Its only JSON-LD is the global Organization block.

**Required:**

1. Include `https://www.urbanfocus.co.za/black-friday` in `sitemap-pages.xml` with a real `<lastmod>`.
2. Emit the following JSON-LD on that page (in addition to the shared Organization), built only from products actually rendered on the page. Use each product’s live title, URL, currency and price; do not invent SKUs or prices.

```json
{
  "@context": "https://schema.org",
  "@type": "CollectionPage",
  "name": "Black Friday Specials",
  "url": "https://www.urbanfocus.co.za/black-friday",
  "description": "Black Friday specials on laptops, networking, CCTV and IT products from Urban Focus. Sale prices include VAT and return to the normal price when the offer ends.",
  "isPartOf": {
    "@type": "WebSite",
    "name": "Urban Focus",
    "url": "https://www.urbanfocus.co.za"
  },
  "mainEntity": {
    "@type": "ItemList",
    "itemListElement": [
      {
        "@type": "ListItem",
        "position": 1,
        "item": {
          "@type": "Product",
          "name": "{product name from the page}",
          "url": "https://www.urbanfocus.co.za/product/{slug}",
          "sku": "{sku from the page}",
          "offers": {
            "@type": "Offer",
            "url": "https://www.urbanfocus.co.za/product/{slug}",
            "priceCurrency": "ZAR",
            "price": "{current sale price, e.g. 439.00}",
            "availability": "https://schema.org/InStock",
            "itemCondition": "https://schema.org/NewCondition"
          }
        }
      }
    ]
  }
}
```

```json
{
  "@context": "https://schema.org",
  "@type": "BreadcrumbList",
  "itemListElement": [
    {
      "@type": "ListItem",
      "position": 1,
      "name": "Home",
      "item": "https://www.urbanfocus.co.za/"
    },
    {
      "@type": "ListItem",
      "position": 2,
      "name": "Black Friday Specials",
      "item": "https://www.urbanfocus.co.za/black-friday"
    }
  ]
}
```

Rules for Offers on this page and on individual product pages:

- `availability` must match the live stock flag (`InStock` / `OutOfStock`). Never mark out-of-stock items as in stock.
- Add `"priceValidUntil": "YYYY-MM-DD"` **only** when that SKU has a stored, confirmed sale end date. If the end date is not in the product record, omit the property. Do not invent 30 November or any other date.
- Do not add `aggregateRating` or reviews.

### P0.4 Resolve SearchAction vs robots.txt

Homepage `WebSite` schema currently has:

```json
"potentialAction": {
  "@type": "SearchAction",
  "target": "https://www.urbanfocus.co.za/shop?q={search_term_string}",
  "query-input": "required name=search_term_string"
}
```

`robots.txt` disallows `/*?q=` and `/search` for every user-agent, including Googlebot and Bingbot.

**Required:**

1. Update the SearchAction to the EntryPoint form:

```json
"potentialAction": {
  "@type": "SearchAction",
  "target": {
    "@type": "EntryPoint",
    "urlTemplate": "https://www.urbanfocus.co.za/shop?q={search_term_string}"
  },
  "query-input": "required name=search_term_string"
}
```

2. Make that search URL crawlable, but keep it out of the index. Preferred approach:
   - Remove the `Disallow: /*?q=` and `Disallow: /*?*q=` rules (keep the other filter disallows).
   - On `/shop?q=…` search-result responses, set `<meta name="robots" content="noindex, follow">` and a canonical that does not accumulate query strings (canonical `/shop` is fine).
   - Leave `/search` and `/track-order` disallowed if those routes are private or duplicate.

Do not leave a SearchAction in the schema that points at a URL robots.txt forbids.

### P0.5 Redirect obvious delivery 404s

These URLs return 404 and should **301** to `https://www.urbanfocus.co.za/shipping-returns`:

- `/delivery`
- `/shipping`
- `/delivery-returns`

---

## P1 — This sprint

### P1.1 Service-area / OnlineStore schema and address policy

**Confirm with Munashe before shipping the address part.** Marketing policy: Urban Focus is a service-area business (nationwide courier from Centurion, Gauteng). There are no walk-ins, and the street address should be hidden. The live site and current JSON-LD nevertheless publish:

`17 Waterloo RD Samrand Business Park, Centurion, Gauteng` (no postal code).

A third-party directory uses `17 Waterloo Rd, Lyttelton, Centurion, 0187`. Do not pick a suburb or postal code that is not confirmed.

**Until the address policy is confirmed, still ship these schema fixes:**

- Change the contact-page type from `LocalBusiness` to `OnlineStore` (or `"@type": ["OnlineStore", "LocalBusiness"]`). Add the same `OnlineStore` block on the homepage (it can live in `@graph` with `WebSite`).
- Replace `"openingHours": "Mon–Fri 8:00–17:00"` with:

```json
"openingHoursSpecification": {
  "@type": "OpeningHoursSpecification",
  "dayOfWeek": ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday"],
  "opens": "08:00",
  "closes": "17:00"
}
```

(Hours taken from the live site: Mon–Fri 8:00–17:00. Do not change the published hours unless Munashe asks.)

- Remove `"priceRange": "$$"`.
- Fix `areaServed`: Limpopo is a province, not a `City`. Prefer a country-level area plus the cities already named on the site:

```json
"areaServed": [
  { "@type": "Country", "name": "South Africa" },
  { "@type": "City", "name": "Centurion", "containedInPlace": { "@type": "AdministrativeArea", "name": "Gauteng", "containedInPlace": { "@type": "Country", "name": "South Africa" } } },
  { "@type": "City", "name": "Pretoria", "containedInPlace": { "@type": "Country", "name": "South Africa" } },
  { "@type": "City", "name": "Johannesburg", "containedInPlace": { "@type": "Country", "name": "South Africa" } },
  { "@type": "City", "name": "Cape Town", "containedInPlace": { "@type": "Country", "name": "South Africa" } },
  { "@type": "City", "name": "Durban", "containedInPlace": { "@type": "Country", "name": "South Africa" } }
]
```

Add Limpopo only as `"@type": "AdministrativeArea", "name": "Limpopo"` if it remains a stated service area; otherwise drop it.

**Address object — two options, pick after Munashe confirms:**

Option A (matches service-area / address-hidden policy — preferred if approved):

```json
"address": {
  "@type": "PostalAddress",
  "addressLocality": "Centurion",
  "addressRegion": "Gauteng",
  "addressCountry": "ZA"
}
```

Also remove the street address from the visible Contact / About / footer copy, and say that Urban Focus delivers nationwide from Centurion, Gauteng, and that collection can be arranged by contacting sales (the shipping page already says collection is by arrangement).

Option B (if the street address is to stay public): use one confirmed NAP only, including suburb and postal code if confirmed, in visible copy and in schema. Do not mix “Samrand Business Park” and “Lyttelton, 0187”.

**Shared Organization block to use once telephone / legalName / address policy are applied** (sameAs URLs are those already on the site; do not invent a LinkedIn URL):

```json
{
  "@context": "https://schema.org",
  "@type": "Organization",
  "name": "Urban Focus",
  "alternateName": ["Urban Focus South Africa", "Urban Focus IT"],
  "url": "https://www.urbanfocus.co.za",
  "logo": "https://www.urbanfocus.co.za/images/logo-stacked.png",
  "image": "https://www.urbanfocus.co.za/images/logo-stacked.png",
  "description": "Urban Focus is a South African IT hardware, electronics and technology supplier. We sell networking equipment, business laptops, servers, CCTV, fibre, VoIP and specialist IT to businesses, integrators, ISPs, schools and public-sector buyers, with nationwide delivery from Centurion, Gauteng.",
  "email": "sales@urbanfocus.co.za",
  "telephone": "+27875501813",
  "address": {
    "@type": "PostalAddress",
    "addressLocality": "Centurion",
    "addressRegion": "Gauteng",
    "addressCountry": "ZA"
  },
  "areaServed": { "@type": "Country", "name": "South Africa" },
  "knowsAbout": [
    "Enterprise networking",
    "Ubiquiti UniFi",
    "MikroTik",
    "Business laptops",
    "CCTV",
    "IT procurement"
  ],
  "contactPoint": {
    "@type": "ContactPoint",
    "telephone": "+27875501813",
    "email": "sales@urbanfocus.co.za",
    "contactType": "sales",
    "areaServed": "ZA",
    "availableLanguage": ["en", "en-ZA"]
  },
  "sameAs": [
    "https://www.facebook.com/urbanfocusonline",
    "https://www.instagram.com/urbanfocusonline/",
    "https://x.com/urbanfocusza",
    "https://www.tiktok.com/@urbanfocussa"
  ]
}
```

If Option B is approved, add the confirmed `streetAddress` and `postalCode` to that `address` object and to the `OnlineStore` block. Do not add `legalName` until the registered entity is supplied.

Homepage should keep `WebSite` (with the fixed SearchAction) + `FAQPage` + `Organization` / `OnlineStore`.

### P1.2 Update `/llms.txt`

The file already exists at `https://www.urbanfocus.co.za/llms.txt` and is allowed in robots.txt. Replace it with the following draft, which uses only facts already published on the site. It deliberately omits the street address (see P1.1). If Option B is approved, a single “Based in Centurion, Gauteng” line may stay; still prefer not to put the street in `llms.txt`.

```text
# Urban Focus

Urban Focus is a South African IT hardware, electronics and technology supplier. We sell networking equipment, business laptops, servers, storage, CCTV, fibre, VoIP, software licensing and specialist IT to businesses, integrators, ISPs, schools, resellers and public-sector buyers, with nationwide courier delivery from Centurion, Gauteng.

> Website: https://www.urbanfocus.co.za/
> Market: South Africa (nationwide delivery from Centurion, Gauteng)
> Audience: businesses, integrators, ISPs, schools, resellers and public-sector buyers across South Africa
> Email: sales@urbanfocus.co.za
> Phone: 087 550 1813
> Hours: Monday–Friday 08:00–17:00 (South Africa time)

## What Urban Focus sells

- Enterprise and SMB networking (Ubiquiti UniFi, MikroTik, TP-Link, fibre, PoE, switching)
- Business laptops, desktops, servers and storage
- CCTV, access control and security electronics
- Specialist IT: hardware security keys, industrial IoT, private cloud and software licensing

## How to order

Shop online at https://www.urbanfocus.co.za/shop or request a formal quotation. Prices are in South African Rand (ZAR) and include VAT where applicable. VAT invoices, nationwide courier delivery and formal quotations are available.

Standard courier delivery is charged at a flat rate of R 150.00 on most orders, with free shipping on orders over R 1,500.00. Large or heavy items may need a manual courier quote. Collection can be arranged by contacting sales.

## Important URLs

- Home: https://www.urbanfocus.co.za/
- Shop: https://www.urbanfocus.co.za/shop
- Brands: https://www.urbanfocus.co.za/brands
- About: https://www.urbanfocus.co.za/about
- Contact: https://www.urbanfocus.co.za/contact
- FAQ: https://www.urbanfocus.co.za/faq
- Shipping & Returns: https://www.urbanfocus.co.za/shipping-returns
- Returns: https://www.urbanfocus.co.za/returns
- Warranty: https://www.urbanfocus.co.za/warranty
- Corporate procurement: https://www.urbanfocus.co.za/b2b/procurement
- Request a quote: https://www.urbanfocus.co.za/b2b/quote
- Upload an RFQ: https://www.urbanfocus.co.za/b2b/rfq
- Knowledge Centre: https://www.urbanfocus.co.za/knowledge-centre
- Black Friday specials: https://www.urbanfocus.co.za/black-friday
- Sitemap: https://www.urbanfocus.co.za/sitemap.xml
```

After Black Friday ends, remove or update the Black Friday line so it does not advertise a sale that is no longer running.

Keep `Allow: /llms.txt` in every robots group (already present).

### P1.3 Product JSON-LD additions (do not invent)

Product pages already output a solid `Product` + `Offer` + `BreadcrumbList`. Keep that pattern. When touching the product schema builder:

```json
{
  "@context": "https://schema.org",
  "@type": "Product",
  "name": "{product name}",
  "description": "{existing product description}",
  "brand": { "@type": "Brand", "name": "{brand}" },
  "sku": "{sku}",
  "mpn": "{mpn if it already exists; otherwise omit}",
  "gtin": "{only if a real GTIN/EAN/UPC is stored; otherwise omit}",
  "image": ["{existing product image URLs}"],
  "url": "https://www.urbanfocus.co.za/product/{slug}",
  "category": "{existing category name}",
  "offers": {
    "@type": "Offer",
    "url": "https://www.urbanfocus.co.za/product/{slug}",
    "priceCurrency": "ZAR",
    "price": "{current selling price, e.g. 439.00}",
    "availability": "https://schema.org/InStock",
    "itemCondition": "https://schema.org/NewCondition",
    "areaServed": { "@type": "Country", "name": "South Africa" },
    "seller": {
      "@type": "Organization",
      "name": "Urban Focus",
      "url": "https://www.urbanfocus.co.za"
    }
  }
}
```

Additions allowed only from real data:

- `priceValidUntil` when a sale end date is stored (see P0.3).
- Optional `hasMerchantReturnPolicy` pointing at https://www.urbanfocus.co.za/returns (14 calendar days, as already published).
- Optional shipping details using the published figures: standard courier R 150.00, free above R 1,500.00, area South Africa. Omit if you cannot implement them accurately.
- If the page shows a “Was” price and a sale price, you may add a `UnitPriceSpecification` / list-price property **only** for the figures already on that page.

**Never add `aggregateRating` or `Review`.**

### P1.4 Category JSON-LD

Keep `CollectionPage` + `ItemList` + `BreadcrumbList`. Fix these:

- `numberOfItems` must be the **total** number of products in the category, not the current page size (several categories currently emit 24, which matches a first page). If you only emit the current page’s items, omit `numberOfItems` or paginate the ItemList honestly.
- Replace generic descriptions of the form “Browse {Name} at Urban Focus” with one real sentence from the category content, in the same style as Networking: “Routers, switches, access points, fibre, PoE and wireless networking for business and home connectivity.” Do not write marketing claims that are not already on the page.

### P1.5 Meta description truncation

Several descriptions are hard-cut at 160 characters mid-word, for example:

- Shop: ends in “expert I”
- Product (Niimbot D11): ends in “tabl”

**Required:** generate meta descriptions (and `og:description` / Twitter description) by truncating on a word boundary at or below 160 characters, with a complete phrase. Do not append “Website: https://www.urbanfocus.co.za/” to the About description (currently 201 characters). Keep `lang="en-ZA"`, canonicals, and the existing Open Graph tags. Prefer a unique `og:image` for `/black-friday` and major categories when a real image already exists; do not generate AI images.

### P1.6 Sitemap hygiene

- Add `<lastmod>` to the 46 core page URLs that currently lack it (home, shop, about, contact, faq, shipping-returns, returns, warranty, legal pages, `/b2b/*`, `/solutions`, `/knowledge-centre`, etc.).
- Harmonise the homepage sitemap loc with the canonical: `https://www.urbanfocus.co.za/`.
- `sitemap-images.xml` is a near-duplicate of `sitemap-products.xml` (same 9,030 product URLs; only `<priority>` differs, 0.6 vs 0.7). Either drop it from the index, or make it a genuine image sitemap that does not duplicate product loc entries. Image tags can stay on `sitemap-products.xml` (already present).

### P1.7 Backup-solutions 404s

These return 404:

- `/backup-solutions`
- `/solutions/backup`
- `/solutions/backup-solutions`
- `/solutions/backup-disaster-recovery`

Live related URLs (do not invent a new page unless Cyber Developers choose to):

- https://www.urbanfocus.co.za/category/specialist-solutions/backup-dr-solutions
- https://www.urbanfocus.co.za/category/software-licences/backup-disaster-recovery
- https://www.urbanfocus.co.za/category/solar-power/power-backup-solutions
- https://www.urbanfocus.co.za/knowledge-centre/ups-backup-power-load-shedding-business

**Required:** 301 the 404 URLs to the single most relevant live URL (recommend `/category/specialist-solutions/backup-dr-solutions` unless a dedicated solutions page is published). If a new solutions page is created, it must use only confirmed catalogue facts.

---

## P2 — Follow-up

### P2.1 robots.txt — optional explicit CCBot group

No change is required to *allow* AI crawlers. GPTBot, OAI-SearchBot, ChatGPT-User, PerplexityBot, Google-Extended, Bingbot, ClaudeBot and Applebot already have explicit Allow groups. CCBot is allowed via `User-agent: *`.

If you add a CCBot group, copy the same Allow/Disallow rules as the other bot groups (including `Allow: /llms.txt`) so a later edit cannot accidentally forget it. After P0.4, do not put `Disallow: /*?q=` back.

Keep:

```text
Host: www.urbanfocus.co.za
Sitemap: https://www.urbanfocus.co.za/sitemap.xml
```

### P2.2 FAQ page outline (site already has a good FAQ)

`/faq` exists and already has matching `FAQPage` schema on `/faq` and the homepage (12 questions). Do not delete those questions. Optional additions below use only facts already published on About / Contact / Shipping & Returns. Update the homepage `FAQPage` so it stays identical to `/faq`. Add a `BreadcrumbList` on `/faq`.

Suggested additional Q&As (copy may be tightened, but do not add claims that are not already on the site):

**Q: Who is Urban Focus?**  
A: Urban Focus is a South African IT hardware, electronics and technology supplier. We sell networking equipment, business laptops, servers, storage, CCTV, fibre, VoIP, software licensing and specialist IT to organisations that need VAT invoices, courier delivery and procurement support. We focus on business and enterprise infrastructure rather than general consumer electronics.

**Q: Where is Urban Focus based, and which areas do you serve?**  
A: We operate from Centurion, Gauteng and deliver nationwide across South Africa, including Johannesburg, Pretoria, Cape Town, Durban and regional centres.

**Q: How do I place an order?**  
A: You can buy on our website or request a formal quotation. Use Request a Quote or Upload RFQ for bulk, corporate and project orders. For everyday orders, checkout is via Paystack.

**Q: What are your business hours?**  
A: Monday to Friday, 08:00–17:00. Our team typically responds within one business day. For urgent orders, call 087 550 1813 or email sales@urbanfocus.co.za.

**Q: How much does delivery cost?**  
(Align this with the shipping page, which already publishes the figures the current FAQ only describes in general terms.)  
A: Standard courier delivery across South Africa is charged at a flat rate of R 150.00 on most orders. Shipping is free on orders over R 1,500.00. Large or heavy items, and some bulk orders, may need a manual courier quote.

**Q: Can I collect an order?**  
A: A collection option is available — contact us to arrange. (Do not describe walk-in hours or invite unscheduled visits unless Munashe asks for that wording.)

Also align the existing “How long will my order take to arrive?” answer with the shipping page: orders are processed within 1–2 business days after payment confirmation, and in-stock items typically ship within 1–3 business days. Do not invent tighter dispatch times.

**Accuracy review (confirm with Munashe, do not silently delete or invent):**

- The FAQ currently states Paystack accepts Apple Pay and Google Pay. Confirm this is true of the live checkout before leaving that sentence.
- Do not add review counts, “best in South Africa” claims, or supplier cost/names.

Keep the existing 12 questions (payment methods, VAT invoices, formal quotes, nationwide delivery, delivery cost, arrival time, returns within 14 calendar days, warranty, genuine products, out of stock / Notify Me / Source a Product, B2B pricing, contact).

### P2.3 Other front-end polish

- Homepage currently has four `<h1>` elements (carousel slides). Use a single H1 and demote the rest to `<h2>` or slide headings.
- Where the visible email is Cloudflare-obfuscated, ensure `sales@urbanfocus.co.za` remains in raw HTML (JSON-LD already has it) and is readable without JavaScript on Contact, About and policy pages if practical.
- Policy pages (`/shipping-returns`, `/returns`, `/warranty`) should gain `WebPage` + `BreadcrumbList` JSON-LD; Organization can stay.

### P2.4 Indexing (ops, not only code)

After P0.1 and the sitemap fixes are on production:

- Submit `https://www.urbanfocus.co.za/sitemap.xml` in Bing Webmaster Tools and, if not already done, Google Search Console, using the approved Urban Focus Google account (urbanfocus15@gmail.com). This task does not include that sign-in.
- A direct Bing search on 22 November 2026 returned no results for `urbanfocus.co.za`. Google already indexes the site. Fixing HTTP 500 and submitting the sitemap is the engineering contribution to that gap.

---

## Acceptance checks

- [ ] `http://urbanfocus.co.za/` and `http://www.urbanfocus.co.za/` 301 to `https://www.urbanfocus.co.za/`.
- [ ] JSON-LD telephone is `+27875501813` everywhere; `legalName` is absent until confirmed.
- [ ] No `aggregateRating` or review schema has been added.
- [ ] `/black-friday` is in `sitemap-pages.xml` and has `CollectionPage` + `ItemList` (+ BreadcrumbList) in raw HTML.
- [ ] Homepage `SearchAction` uses `EntryPoint` `urlTemplate`, and `/shop?q=` is crawlable with `noindex, follow`.
- [ ] `/delivery`, `/shipping` and `/delivery-returns` 301 to `/shipping-returns`.
- [ ] `/llms.txt` matches the approved draft and remains allowed in robots.txt.
- [ ] Product and shop meta descriptions no longer end mid-word.
- [ ] `robots.txt` still allows GPTBot, OAI-SearchBot, ChatGPT-User, PerplexityBot, Google-Extended, Bingbot, ClaudeBot, Applebot and (via `*` or an explicit group) CCBot, and still declares the sitemap.
- [ ] Changes shipped only via Cyber Developers’ release process, after Munashe’s approval of production deploy and of the address-policy choice in P1.1.
