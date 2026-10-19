# Meta app setup for WapHub (one time, Super Admin)

Where WapHub's "Connect with Facebook" values come from: App ID, App Secret, WhatsApp Embedded Signup configuration ID, and webhooks. It works like Connexxa's `tbl_waEmbeddedSetupDetails` row: you do it once and every client then only clicks **Connect with Facebook**.

`<API>` = the backend URL (for example `https://app.example.com/WapHubBackend`)
`<APP>` = the frontend URL the clients open

---

## 1. Create the Meta app

1. Go to **developers.facebook.com → My Apps → Create app**.
2. Use case: **Other → Business** (or "Connect with customers through WhatsApp").
3. Link it to **your company's Business portfolio**, the one that will be verified.
4. **App settings → Basic**:
   - **App ID**: copy it. This is WapHub's *Client ID*.
   - **App Secret**: click Show and copy it. This is WapHub's *Client Secret*. Never share it.
   - Fill in App domains (the domains of `<APP>` and `<API>`), Privacy Policy URL, Terms URL, category and app icon.
   - Add Platform → **Website** → Site URL = `<APP>`.

## 2. Facebook Login for Business (redirect + SDK)

1. Add product → **Facebook Login for Business** → **Settings**:
   - **Valid OAuth Redirect URIs**: `<API>/api/social/callback/meta`
   - **Login with the JavaScript SDK**: Yes
   - **Allowed Domains for the JavaScript SDK**: `<APP>` (only https; add `http://localhost:5173` only on a test app)

## 3. WhatsApp product + Embedded Signup configuration ID

1. Add product → **WhatsApp**.
2. To let *other* businesses connect their numbers, the app must be a **Tech Provider**. Steps:
   - Business portfolio → Security centre → **Business verification**: complete it.
   - App Dashboard → WhatsApp → follow the **Become a Tech Provider** steps.
3. **Facebook Login for Business → Configurations → Create configuration**:
   - Login variation: **WhatsApp Embedded Signup**
   - Access token: **System-user access token**, expiry **Never**
   - Assets: **WhatsApp accounts**
   - Permissions: `whatsapp_business_management`, `whatsapp_business_messaging` (and `business_management`)
   - Save, then copy the **Configuration ID**. This is WapHub's *Embedded Signup configuration ID*.

## 4. Webhooks (messages, statuses, lead forms)

The verify token for both webhooks is the **Webhook Verify Token** shown in WapHub → Super Admin → Social Gateway Settings → Meta. Click "Regenerate" if it is empty, then Save.

1. **WhatsApp → Configuration → Webhook**:
   - Callback URL: `<API>/api/webhooks/meta`
   - Verify token: the one above
   - Subscribe the field **messages** (plus `message_template_status_update` for template approvals).
2. **Webhooks (Page object)**, for Lead Ads and Page events:
   - Callback URL: `<API>/api/social/webhook/meta`
   - Verify token: the same one
   - Subscribe **leadgen** (and `feed` / `messages` if Social Inbox is used).

## 5. Permissions and Live mode

1. **App Review → Permissions and features**: request **Advanced access** for what you use:
   - WhatsApp: `whatsapp_business_management`, `whatsapp_business_messaging`, `business_management`
   - Social / Ads: `pages_show_list`, `pages_read_engagement`, `ads_management`, `ads_read`
   - Lead Ads: `leads_retrieval`, `pages_manage_metadata`
   - Social Inbox / posting: `pages_messaging`, `instagram_basic`, `instagram_manage_messages`, `pages_manage_posts`, `instagram_content_publish`
2. Switch the app to **Live**.
   - Until review passes, only people with a role on the app (admins, developers, testers) can connect.

## 6. Put the values into WapHub

Super Admin → **Social Gateway Settings**:

1. **Meta (Facebook & Instagram)**:
   - Client ID = App ID
   - Client Secret = App Secret
   - Redirect URI = `<API>/api/social/callback/meta`
   - Enabled ✓ → **Save**
2. Tick **Extra permissions** only for the ones approved in step 5, then Save.
3. **WhatsApp Embedded Signup** → paste the Configuration ID → **Save**.

Values are stored in the database: `social_provider_configs` (encrypted) and `platform_settings`. Nothing goes in `.env`. The same can be set through the API:

- `POST /api/admin/social/provider-configs/meta`
- `PUT /api/admin/meta-whatsapp-signup`

## 7. Check

- Log in as a client on a Meta plan → **Channels → Add channel → Connect with Facebook**. The popup should open.
- Pick a business and number, enter the 2-step PIN. The number shows **Connected**.
- Send a WhatsApp message to that number. It should appear in the client's **WhatsApp Inbox**, which proves the webhook works.
