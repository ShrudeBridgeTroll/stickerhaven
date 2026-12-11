# StickerHaven — Custom Sticker Studio

A complete custom-sticker quote-request website with a warm, craft-market-inspired storefront, mobile layout, original artwork preview, private file uploads, an owner dashboard, CSV exports, and an editable local market/show schedule.

## What is included

- Customer storefront: `index.html`
- Creative custom sticker form: image upload, text, color, style, artwork zoom/rotation, shape, size, quantity, finish, weather-resistant request, notes, date, contact details, shipping or show pickup
- Live, illustrative sticker mockup and an optional preview PNG sent with the order
- Server-side PHP backend: `api/order.php` (file and form validation, anti-spam cooldown, quote request storage)
- Owner dashboard: `admin.html` with private login, order list, file downloads, status updates, CSV export, password change, and the ability to add or remove actual show dates
- Public market schedule: `api/shows.php`
- Private order files stored **outside `public_html`**, not in publicly accessible folders
- Privacy page: `privacy.html`

## IMPORTANT BEFORE YOU LAUNCH

This is a **quote request website, not an online store with payments**. It does not collect credit card information or automatically confirm manufacturing prices. Lindsey must approve artwork and give a final price. Stickers shown in the storefront are design ideas, not confirmed in-stock merchandise.

**You must customize the site before public use:**
1. Change the placeholder brand info and copy as desired. StickerHaven is the project name used here, and the craft-show photo is an **inspiration image provided by the requester**, not independently verified as Lindsey's booth. Swap it for real shop/booth photos if appropriate.
2. Set your business contact email in `api/config.php` (`NOTIFICATION_EMAIL` for order notices; `REPLY_FROM_EMAIL` for a mailbox on your domain if available). Email notices rely on the hosting provider's PHP `mail()` capability and are not guaranteed. Requests save to the dashboard even if email notifications fail.
3. Provide a real public email/contact channel in the site's footer and privacy page. Currently the site guides customers to the contact/quote form rather than using a fake email address.
4. Review `privacy.html` to reflect actual business operations and local legal requirements.
5. Change the administrator password immediately after logging in.
6. Add real market dates and locations in the dashboard before advertising pickup dates.
7. **Enable HTTPS**, test the order flow on your actual host, and confirm upload size limits and private storage permissions.

## SiteGround deployment (PHP shared hosting)

No npm installation, React build, database, or paid hosting integration is necessary. This project uses HTML, CSS, browser JavaScript, and PHP 8.1+ with Fileinfo and PHP sessions.

1. In SiteGround Site Tools, find **Site > File Manager**, or use SFTP.
2. Open the site's domain `public_html` folder. Back up any existing site files first.
3. Upload the **contents** of `stickerhaven-site`, not the outer folder, into the correct webroot. Keep the `api`, `assets`, `index.html`, `admin.html`, CSS, JS, `.user.ini`, and `.htaccess` in place. Do **not** upload the private administrator credential text file.
4. Visit the site's home URL, then visit `/admin.html` and sign in with the temporary credentials from the **separate private credentials file**, provided alongside this site ZIP. Change the password in the dashboard.
5. The backend creates `.stickerhaven-private` in the parent directory beside `public_html` on first submission/login. Ensure PHP can write to that parent directory. In some SiteGround layouts, directory permissions may need adjustment; do NOT move uploads into public_html just to resolve this.
6. Submit a small test sticker request and check the new request in `/admin.html`. Test image download, status changes, and a show event. Delete the test files on the server when finished if desired.
7. If a 12 MB upload fails despite the website setting, increase `upload_max_filesize` and `post_max_size` to at least 16M and 20M respectively using SiteGround's PHP Manager configuration; `.user.ini` is included as a starting hint.

### Local development

Requires PHP. From the folder `stickerhaven-site`:

```bash
php -S localhost:8000
```

Then visit `http://localhost:8000/` and `http://localhost:8000/admin.html`. Opening `index.html` directly from disk will preview the design, but **cannot submit orders or load the show schedule** without PHP.

### Code and privacy notes

- PHP file validation accepts PNG, JPEG, WEBP and PDF, max 12 MiB, using actual MIME inspection. Rejects executable/SVG uploads.
- Per-IP cooldown is 15 seconds. Hosts may optionally add CAPTCHA or additional abuse protection as needed. This starter does not have an external anti-spam provider.
- Data is stored as JSON on the host, not synced to email or external cloud software. Back up private folders regularly. PHP email notice configuration is optional.
- Password authentication is session-based, hashed, and supports password changes. The first login email is `owner@stickerhaven.local` (only a login identifier, not a deliverable mailbox), and the temporary password is in the separate private credential file. Admins should change this default identifier in `api/config.php` if desired.
- Customer records are retained until you manually remove them. Use the hosting file manager to delete private order files when appropriate; coordinate with your own legal and accounting retention requirements.
- If you intend to accept full online payments, shipping label purchase, or automated proof approvals, those integrations still need configuration (e.g. Stripe or Square with server-side verification).

### File map

```
site/
  index.html           customer storefront and custom design form
  admin.html           private owner dashboard
  privacy.html         editable policy
  app.js               previews and form submission
  admin.js             admin UI and show manager
  styles.css           shop styles
  admin.css            dashboard styles
  assets/              booth image and original SVG category illustrations
  api/
    config.php         admin hash, owner email options
    _core.php          server security/storage helpers
    order.php          order saving and safe uploads
    admin.php          admin actions, CSV and downloads
    shows.php          public show calendar data
  .htaccess            Apache security and index rules
  .user.ini            suggested upload limits
```

### Changes that Lindsey can make without a developer

Log into `/admin.html` to manage request statuses, download artwork, change the admin password, and publish upcoming markets. Page copy, existing design idea illustrations and pricing options can be edited directly in HTML and JavaScript. The storefront intentionally avoids fixed pricing because quotes depend on production costs and artwork review.
