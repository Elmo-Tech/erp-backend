# Arabic customer lookup in the assistant

Customer lookup is deterministic; it does not use an AI model to guess identities or a static dictionary of names. Original display, company and legal names are never modified.

## Matching rules

Search comparisons apply Unicode NFKC normalization where the runtime supports it, unify `أ`, `إ`, `آ` and `ٱ` to `ا`, remove Arabic vowel marks and tatweel, collapse Unicode whitespace and lowercase text. A normalized substring match preserves the previous partial-name lookup behavior. All normalized matches participate in ambiguity detection; a byte-exact spelling does not silently override another customer with an equivalent spelling.

`ة` / `ه`, `ى` / `ي`, standalone hamza, and hamza on waw/yaa are not merged as exact identities. When no normalized matches exist, bounded Unicode Levenshtein distance ranks near spellings across full names and contiguous word windows. Short or unrelated inputs are rejected rather than returning arbitrary records. Distance thresholds are one edit for 3–7 characters, two for 8–14, and three for longer names. Suggestions are not confidence percentages or identity evidence.

## Selection and authorization

Normalized matches and approximate `suggestions` are separate tool fields. Even one approximate suggestion sets `requiresSelection=true` and does not resolve a client ID for action preparation. Within a turn, suggested IDs stay blocked even if the model re-searches the canonical name or ID. The assistant must ask the employee to select a customer in a new message and perform a fresh authorized lookup. Exact ID queries retain the existing check that the employee supplied the ID in the current turn. Executing an action still requires its explicit confirmation card.

`viewAny` is checked before lookup. Per-record `view` policy checks run before matching, ranking and result limits. Soft-deleted customers remain excluded. Only the original minimal customer ID/name labels are returned. Results are capped at ten normalized matches or five suggestions, with `hasMore` indicating additional authorized candidates.

## Implementation limits

No schema migration, new dependency, model download or data rewrite is needed. The current local directory is small; lookups stream minimal fields in batches of 200, retain bounded result sets, and do not arbitrarily stop after a fixed number of records. Runtime is linear in the directory size, not an indexed search. A larger production directory should use maintained normalized search columns/indexes rather than treating this as constant-time search. This change affects the assistant's customer lookup, not the separate CRM list filters or project/task title lookup.
