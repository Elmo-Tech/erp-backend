# Saved assistant action receipts

Conversation saves accept messages containing `role`, `content`, and optional `actionIds` for assistant messages. References must belong to the authenticated actor and the same conversation. Legacy `actions` snapshots are ignored: client-supplied status, fields, results and links are never authoritative.

Reads hydrate cards from the current action records, recheck authorization, and always mark them `readOnly: true`. History cannot revive confirmation buttons or execute/cancel an action. Current executed/cancelled statuses and result links remain visible after refresh. The frontend serializes saves, saves action references after a card response, aborts work across account changes, and restores the selected conversation using only an owner-scoped UUID in session storage; transcripts are not stored there.

Older transcripts omitted action references. Up to the latest 50 authorized executed/cancelled orphan receipts are recovered separately in chronological order. These server projections carry `receiptOnly: true`; the frontend displays them but excludes them from subsequent transcript writes and model history. Reads do not rewrite transcripts or action/business records. The normal 200-message save limit remains in effect.

Verification covers both completed statuses after remount, forged/cross-owner/cross-conversation references, revoked permissions, legacy recovery, delayed saves and responses, owner isolation, expiry, and read-only cards. Browser verification uses an existing completed receipt and performs no live business execution or cancellation.
