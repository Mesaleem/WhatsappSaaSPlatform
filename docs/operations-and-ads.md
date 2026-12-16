# Operations and Meta Ads

## Release

Deploy the backend from master using the existing deploy.sh. Check that the migration 2026_12_16_100000_add_operations_and_meta_tools ran before uploading the new frontend. Extract the UI ZIP into the frontend root. Keep the existing WebHubs scheduler running once per minute.

## Monitoring and accounting

Open Dashboard → Operations as a Super Admin. Refresh report reloads the latest values. The scheduler indicator reads the shared cache heartbeat. Failed jobs counts all rows still retained in the failed jobs table. The 24-hour counts cover failed message dispatches, leads received with at least one unresolved notification error and campaigns with recent provider errors. These populations can overlap.

To enable the hourly backup check, point BACKUP_MONITOR_FILE at a readable, completed local backup outside the public directory. A stable filename or a symlink updated after a successful backup works. BACKUP_MAX_AGE_HOURS defaults to 30. Reload cached configuration after changing the environment. The monitor checks timestamp and size and logs a warning at most once every six hours. Maintain separate backups and periodically rehearse a restore with ops:verify-restore on a separate copy.

Monthly estimated margin uses paid INR invoice totals by paid timestamp in India, minus confirmed commission and the operating costs entered for that client and month. Re-entering costs replaces the previous amount. Missing costs leave the estimate blank. Pending commissions are excluded until confirmed. This view is an operational estimate and omits any unrecorded expenses or taxes.

New plan payments recorded manually by an agent place that invoice's commission in review. Verify the corresponding receipt independently before approving or rejecting. The review saves the reviewer, decision time and explanation. Approval makes the commission eligible for the existing payout process. Existing commissions and online payments retain their current workflow.

## Ads and CRM

- In Instant Lead CRM filter by a WapHub campaign, or search by ad ID, campaign or ad name. Export uses the same filters. Ad matching requires an exact ad ID for this business. A shared form alone cannot identify the campaign.
- Open a lead to investigate an owner alert or welcome failure. Fix the displayed issue, check consent and delivery history, then retry just the failed recipient. A successful retry uses the usual quota. Check WhatsApp directly if delivery is unconfirmed.
- Configure round-robin assignment in CRM Settings. The budget guard detects external stops at its scheduled check. A campaign being enabled does not confirm delivery.
- AI performance review uses up to seven days of synced daily totals and the existing credit meter. No recommendations change a campaign. Use Run again to edit a duplicate. Review the creative, dates, account and budget before launch.
- Import from Meta reads one batch of ads and their parent campaign details at a time. Use Import next batch to continue. The library retains snapshots, including ads that later disappear on Meta. Refresh by importing again. Imported ads are excluded from automatic pause rules.
- A/B testing uses two existing ads, split 50/50. A confirmed submission can affect spend. Verify account eligibility, budget and schedule before submitting. An unconfirmed response requires checking Meta Experiments. Results display the high-performing IDs returned by Meta.
- For conditional answers use an existing Meta question group ID on the selected Page. Review the form on Meta before spending. Creating the conditional group itself still requires Meta.
