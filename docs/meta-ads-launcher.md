# WapHub Meta Ads Launcher

## Release checklist

1. Deploy the backend from master with `bash deploy.sh` in WebHubs. This runs the migration adding nullable `ad_campaigns.last_objective_results` and refreshes the route cache. The existing lead counts stay separate.
2. Check `php artisan route:list --path=api/social/ads` for GET and POST on lead-forms and GET on creative-assets, delivery and page-setup.
3. Upload the UI archive contents to the frontend webroot. Keep the production API at `https://sahilmoney.in/WebHubs/api`.
4. Check the Meta app's Page permissions before enabling form creation. With Facebook Login for Business, add `pages_manage_ads` in the Meta login configuration. With standard OAuth, enable **Create Meta Instant Forms** in WapHub's Social Gateway Settings after the app has access. Reconnect Pages that lack the permission. Keep the Lead Ads permission group and leadgen webhook subscription enabled for CRM sync.
5. Use an authorised test Page for publication checks. A draft and preview stay in WapHub. **Publish privacy policy** creates a publicly readable URL. **Publish form to Meta** creates a real reusable Page form. **Launch Campaign** can spend money.

## Objective and format coverage

| Meta objective | WapHub choices | Assets |
| --- | --- | --- |
| Leads | Instant form | Page, form and external site or WapHub landing page |
| Engagement | Messenger, Click to WhatsApp, post engagement, video views | Page, linked Business number for WhatsApp, video for ThruPlay |
| Traffic | Website visits or Instant Experience | Website URL or published experience |
| Awareness | Reach | Page, creative or published post |
| Sales | Website conversions | Pixel and event |
| App promotion | App installs | Meta App ID and a full Google Play or Apple App Store listing URL |

The creative step lists compatible formats. Automatic placements or manual Feed, Reels and Stories placements remain available where supported. Account, region and placement restrictions still apply.

- Single image or video uses WapHub uploads. Slideshow converts 3–7 photos into a square MP4 on supported browsers. A prepared video can also be uploaded.
- Carousel uses 2–5 image cards, with at least 3 for app installs. Lead and app cards share the destination.
- Existing Page posts use the original post content. Select a published post or enter its numeric post ID without the Page prefix.
- Instant Experience uses a previously published Page experience. Collection needs four distinct non-cover photo element IDs. Catalog collection uses a photo-first storefront with an existing product set and footer.
- Flexible ads use 2–10 existing ad-account image hashes or video IDs with shared text and CTA. Available for Sales and App promotion.
- The library shows up to 50 items per lookup. The form picker requests up to 100 non-archived results from the first Meta page.

## Lead forms and verification

Select the Facebook Page first. Under **Creative & Hook Copy**, choose an existing form or create a new one. English and Hindi apply to standard fields. Write the custom text in the language of the audience. Review the advertiser's privacy policy and open its URL before publishing. If you use the WapHub policy page, leave it published while the form uses it.

If the publication response is lost, refresh the list before retrying. Do not launch again to check delivery. Open the campaign list and use **Refresh delivery**. A campaign can be enabled while Meta is processing or reviewing the ad.

For an end-to-end check use the [Meta Lead Ads Testing Tool](https://developers.facebook.com/tools/lead-ads-testing) with a test Page and controlled contact details. Check automatic welcome messages and notifications first. Confirm one corresponding lead appears under the correct client, then check the CRM integration if enabled. The Page subscription indicator alone does not demonstrate successful lead delivery.

Meta controls account verification, billing, permissions, review, publishing eligibility, and some account-specific features. Creating a catalog, building an Instant Experience, registering a mobile app and Meta-only form variants are outside this launcher.

## References

- [Meta campaign objectives](https://developers.facebook.com/docs/marketing-api/reference/ad-campaign-group/)
- [Creating lead forms](https://developers.facebook.com/docs/marketing-api/guides/lead-ads/create/)
- [Mobile app ads](https://developers.facebook.com/docs/marketing-api/mobile-app-ads/)
- [Collection ads](https://developers.facebook.com/docs/marketing-api/guides/collection/)
- [Flexible ad format](https://developers.facebook.com/docs/marketing-api/flexible-ad-format/)
