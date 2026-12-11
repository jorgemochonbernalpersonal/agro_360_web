# Historical official-report fixtures (HEAD cec05b15)

Synthetic documents issued by the code at commit `cec05b1517a3752146b0f04b89e3ef6bc32d9c1e`, before the SEG-PHYTO-INDIRECT-4A candidate. They prove that reports signed by that code still verify with the candidate, without regenerating the PDF or recomputing the signature.

## Content

Each `*.json.gz` holds `generated_from`, `pdf_engine`, `report` (persisted row fields), `signed_payload` and `pdf_base64` (a real dompdf PDF).

| Fixture | Type | sha256 of the .json.gz | sha256 of the PDF |
|---|---|---|---|
| notebook_whole_campaign | full_digital_notebook | a64c73fd2f6a657cf98e89bbb625afbc673ccb178009b32e629e725d4f5f984f | b74ff248d6716a6ecdc9feba0c5146b1b0dc1aa23eddb2e206045d5b589a7fa8 |
| notebook_batch_period | full_digital_notebook | 44a03387d1f50b9dc6cc8489a48439e0a44b637917028ce161d9a6fe394e7d62 | dd576d89b7c2584bf42b8e06ebea1c70e258a2e6b482887a00bfcbb97ed227bc |
| phytosanitary_period | phytosanitary_treatments | aa2c6b8af1585460b63d1d7feda085214d24ed102f4e8f25a9e62992e35701f1 | 02a99ca4ca32f6c2d99beed4fa8713b613a18f24c1eeb2581915ab1576330b50 |

The PDF hash is also the `pdf_hash` stored in each report's `signature_metadata`.

## Provenance and data

- All data comes from model factories (Faker) and the project test scenario. No real users, documents, or production data.
- The only e-mail address is a Faker `example.com` address. No private paths, no `.env` values.
- Scanned: fixture JSON and PDF bytes contain no workstation paths, no personal names of the maintainers, and no `base64:` key material.

## Generation procedure

`HistoricalFixtureGenerator.php.txt` is the throwaway generator (`.txt` so PHPUnit never runs it).

1. Export HEAD `cec05b15` into an isolated directory (`git archive`), copy `vendor`, and create `bootstrap/cache` and `storage/*`.
2. Copy the generator to `tests/Feature/HistoricalFixtureGeneratorTest.php` in that copy only and set `OUT` to an output directory.
3. Run it with `agro365_test` and the `phpunit.xml` settings (frozen clock `2026-06-20 10:00:00`, `Model::preventLazyLoading(false)`, `Storage::fake`).
4. The generator self-verifies under HEAD: the PDF hash equals `pdf_hash` and `verifySignatureHash(signed_payload)` is true.
5. Gzip each JSON into this directory. Remove the isolated copy.

## Dependencies and limits

- Verification depends on the `APP_KEY` set in `phpunit.xml` (a test key). Changing it makes every fixture fail by design; the fixtures are not valid against any other key.
- Requires the test database `agro365_test` and the same test environment as `phpunit.xml`.
- The payloads cover whole-campaign and period notebooks and a period phytosanitary report. Incomplete historical metadata is simulated in tests, not captured here.
- Do not regenerate the fixtures to make a failing test pass: a failure means the candidate no longer verifies HEAD-issued documents.
