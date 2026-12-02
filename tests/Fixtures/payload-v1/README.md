# Payload v1 fixtures

Each file is one feed page in Payload v1, produced by core and checked by
`tests/ReadPath/PayloadV1FixturesTest.php`. Renderers and ports to other
languages can use them as the expected shape.

Values that differ per run are placeholders: `<id>`, `<time>`, `<entity_ref>`, `<media_ref>`, and
`<sync_token>`-style names for tokens and cursors. Within payload major 1 these
files only gain fields; a removed or renamed field is a breaking change.
