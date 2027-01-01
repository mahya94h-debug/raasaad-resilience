import json
import pathlib
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
SPEC = json.loads((ROOT / 'api/openapi.json').read_text(encoding='utf-8'))

class ArchiveContractTests(unittest.TestCase):
    def test_openapi_version_and_paths(self):
        self.assertEqual(SPEC['openapi'], '3.1.0')
        self.assertIn('/v1/sources', SPEC['paths'])
        self.assertIn('/v1/captures', SPEC['paths'])
        self.assertIn('/health/ready', SPEC['paths'])

    def test_tenant_site_claim_endpoints_are_scoped_and_authenticated(self):
        paths = [
            '/v1/tenants/{tenantId}/site-claims',
            '/v1/tenants/{tenantId}/site-claims/{claimId}',
            '/v1/tenants/{tenantId}/site-claims/{claimId}/verify',
            '/v1/tenants/{tenantId}/captures/{captureId}',
        ]
        for path in paths:
            operations = SPEC['paths'][path]
            operation = operations.get('post') or operations.get('get')
            self.assertIn('serviceBearer', operation['security'][0])
            self.assertTrue(any(p['name'] == 'tenantId' and p['in'] == 'path' for p in operation['parameters']))

    def test_tenant_claim_list_is_authenticated(self):
        operation = SPEC['paths']['/v1/tenants/{tenantId}/site-claims']['get']
        self.assertIn('serviceBearer', operation['security'][0])
        self.assertTrue(any(p['name'] == 'tenantId' and p['in'] == 'path' for p in operation['parameters']))

    def test_capture_schema_supports_tenant_binding(self):
        schema = SPEC['components']['schemas']['CaptureCreate']
        self.assertIn('tenantId', schema['properties'])
        self.assertIn('sourceId', schema['required'])

    def test_mutations_require_service_auth(self):
        for path in ('/v1/sources', '/v1/captures'):
            operation = SPEC['paths'][path]['post']
            self.assertTrue(operation.get('security'))
            self.assertIn('serviceBearer', operation['security'][0])

    def test_capture_rejects_arbitrary_absolute_urls(self):
        schema = SPEC['components']['schemas']['CaptureCreate']
        self.assertNotIn('url', schema['properties'])
        self.assertIn('sourceId', schema['required'])
        self.assertIn('path', schema['required'])
        self.assertFalse(schema['additionalProperties'])

    def test_operator_review_endpoints_use_separate_credentials(self):
        queue = SPEC['paths']['/v1/operator/sources/review-queue']['get']
        decision = SPEC['paths']['/v1/operator/sources/{sourceId}/decision']['post']
        self.assertIn('operatorBearer', queue['security'][0])
        self.assertIn('operatorBearer', decision['security'][0])
        self.assertEqual(
            set(decision['requestBody']['content']['application/json']['schema']['properties']['action']['enum']),
            {'approve', 'reject', 'pause', 'resume'}
        )

    def test_robots_policy_ingestion_uses_operator_credentials_and_strict_payload(self):
        operation = SPEC['paths']['/v1/operator/sources/{sourceId}/robots-policy']['post']
        self.assertIn('operatorBearer', operation['security'][0])
        schema = operation['requestBody']['content']['application/json']['schema']
        self.assertFalse(schema['additionalProperties'])
        self.assertEqual(schema['properties']['robotsTxt']['maxLength'], 12000)
        self.assertEqual(set(schema['properties']['fetchStatus']['enum']), {'available', 'unavailable'})

    def test_npm_file_rights_review_uses_operator_credentials(self):
        queue = SPEC['paths']['/v1/operator/npm/files/review-queue']['get']
        decision = SPEC['paths']['/v1/operator/npm/files/{fileId}/decision']['post']
        self.assertIn('operatorBearer', queue['security'][0])
        self.assertIn('operatorBearer', decision['security'][0])
        schema = decision['requestBody']['content']['application/json']['schema']
        self.assertFalse(schema['additionalProperties'])
        self.assertEqual(set(schema['properties']['action']['enum']), {'approve', 'deny', 'revoke'})
        self.assertIn('licenseEvidenceUri', schema['properties'])

    def test_worker_lease_endpoints_use_dedicated_credentials(self):
        claim = SPEC['paths']['/v1/worker/captures/claim']['post']
        complete = SPEC['paths']['/v1/worker/captures/{captureId}/complete']['post']
        fail = SPEC['paths']['/v1/worker/captures/{captureId}/fail']['post']
        for operation in (claim, complete, fail):
            self.assertIn('workerBearer', operation['security'][0])
        self.assertEqual(
            claim['requestBody']['content']['application/json']['schema']['properties']['leaseSeconds']['minimum'],
            30
        )
        self.assertEqual(
            complete['requestBody']['content']['application/json']['schema']['required'],
            ['leaseToken', 'sha256']
        )
        self.assertEqual(
            fail['requestBody']['content']['application/json']['schema']['required'],
            ['leaseToken', 'errorCode']
        )
        self.assertEqual(SPEC['components']['securitySchemes']['workerBearer']['bearerFormat'], 'dedicated worker credential')

    def test_source_requires_rights_and_policy(self):
        schema = SPEC['components']['schemas']['SourceCreate']
        self.assertIn('rightsBasis', schema['required'])
        self.assertIn('policyVersion', schema['required'])
        self.assertEqual(set(schema['properties']['rightsBasis']['enum']), {'public_access_policy', 'open_license', 'explicit_authorization'})

    def test_limits_are_bounded(self):
        source = SPEC['components']['schemas']['SourceCreate']['properties']
        self.assertEqual(source['maxRequestsPerMinute']['maximum'], 30)
        self.assertEqual(source['retentionDays']['maximum'], 3650)

    def test_library_metadata_ingestion_is_authenticated_and_metadata_only(self):
        operation = SPEC['paths']['/v1/library/catalog-items']['post']
        self.assertIn('serviceBearer', operation['security'][0])
        schema_ref = operation['requestBody']['content']['application/json']['schema']['$ref']
        schema = SPEC['components']['schemas'][schema_ref.rsplit('/', 1)[-1]]
        self.assertFalse(schema['additionalProperties'])
        self.assertIn('rightsBasis', schema['required'])
        self.assertIn('rightsEvidence', schema['required'])
        self.assertIn('sourceUrl', schema['required'])
        self.assertNotIn('fileBytes', schema['properties'])
        self.assertNotIn('contentUrl', schema['properties'])
        self.assertEqual(
            set(schema['properties']['rightsBasis']['enum']),
            {'public_domain', 'open_license', 'explicit_authorization'}
        )

    def test_library_review_requires_separate_operator_credential(self):
        queue = SPEC['paths']['/v1/operator/library/review-queue']['get']
        decision = SPEC['paths']['/v1/operator/library/catalog-items/{itemId}/decision']['post']
        self.assertIn('operatorBearer', queue['security'][0])
        self.assertIn('operatorBearer', decision['security'][0])
        schema = decision['requestBody']['content']['application/json']['schema']
        self.assertFalse(schema['additionalProperties'])
        self.assertEqual(set(schema['properties']['action']['enum']), {'approve', 'reject'})

    def test_systemd_runtime_isolated_and_hardened(self):
        base = ROOT / 'deploy' / 'systemd'
        worker = (base / 'raasaad-resilience-worker.service').read_text(encoding='utf-8')
        operator = (base / 'raasaad-resilience-robots.service').read_text(encoding='utf-8')
        audit = (base / 'raasaad-resilience-audit.service').read_text(encoding='utf-8')
        indexer = (base / 'raasaad-resilience-indexer.service').read_text(encoding='utf-8')
        restorer = (base / 'raasaad-resilience-restore@.service').read_text(encoding='utf-8')
        for unit in (worker, operator, audit, indexer, restorer):
            self.assertIn('NoNewPrivileges=yes', unit)
            self.assertIn('ProtectSystem=strict', unit)
            self.assertIn('ProtectHome=yes', unit)
            self.assertIn('CapabilityBoundingSet=', unit)
            self.assertIn('MemoryDenyWriteExecute=yes', unit)
        self.assertIn('User=raasaad-resilience-worker', worker)
        self.assertIn('ReadWritePaths=/var/lib/raasaad-resilience/objects', worker)
        self.assertIn('User=raasaad-resilience-operator', operator)
        self.assertIn('EnvironmentFile=/etc/raasaad-resilience/operator.env', operator)
        self.assertIn('User=raasaad-resilience-auditor', audit)
        self.assertIn('RestrictAddressFamilies=AF_UNIX', audit)
        self.assertNotIn('AF_INET', audit)
        self.assertNotIn('ReadWritePaths=', audit)
        self.assertIn('ReadOnlyPaths=/var/lib/raasaad-resilience/objects', audit)
        self.assertIn('User=raasaad-resilience-indexer', indexer)
        self.assertIn('RestrictAddressFamilies=AF_UNIX', indexer)
        self.assertIn('ReadOnlyPaths=/var/lib/raasaad-resilience/objects', indexer)
        self.assertIn('ReadWritePaths=/var/lib/raasaad-resilience/index', indexer)
        self.assertIn('User=raasaad-resilience-restorer', restorer)
        self.assertIn('RestrictAddressFamilies=AF_UNIX', restorer)
        self.assertIn('ReadOnlyPaths=/var/lib/raasaad-resilience/objects', restorer)
        self.assertIn('ReadWritePaths=/var/lib/raasaad-resilience/restore-staging', restorer)

    def test_runtime_secrets_are_examples_only_and_separated(self):
        worker = (ROOT / 'deploy/env/worker.env.example').read_text(encoding='utf-8')
        operator = (ROOT / 'deploy/env/operator.env.example').read_text(encoding='utf-8')
        auditor = (ROOT / 'deploy/env/audit.env.example').read_text(encoding='utf-8')
        indexer = (ROOT / 'deploy/env/indexer.env.example').read_text(encoding='utf-8')
        restorer = (ROOT / 'deploy/env/restore.env.example').read_text(encoding='utf-8')
        self.assertIn('RESILIENCE_WORKER_TOKEN=REPLACE_', worker)
        self.assertNotIn('RESILIENCE_OPERATOR_TOKEN', worker)
        self.assertIn('RESILIENCE_OPERATOR_TOKEN=REPLACE_', operator)
        self.assertNotIn('RESILIENCE_WORKER_TOKEN', operator)
        self.assertNotIn('PASSWORD', auditor)
        self.assertIn('RESILIENCE_OBJECT_STORE_ROOT=', auditor)
        self.assertIn('RESILIENCE_CDXJ_INDEX_PATH=', indexer)
        self.assertNotIn('RESILIENCE_WORKER_TOKEN', indexer)
        self.assertIn('RESILIENCE_RESTORE_STAGING_ROOT=', restorer)
        self.assertNotIn('RESILIENCE_WORKER_TOKEN', restorer)

    def test_cdn_rights_review_is_operator_only_and_fail_closed(self):
        queue = SPEC['paths']['/v1/operator/cdn/review-queue']['get']
        decision = SPEC['paths']['/v1/operator/cdn/artifacts/{artifactId}/decision']['post']
        self.assertIn('operatorBearer', queue['security'][0])
        self.assertIn('operatorBearer', decision['security'][0])
        schema = decision['requestBody']['content']['application/json']['schema']
        self.assertFalse(schema['additionalProperties'])
        self.assertEqual(set(schema['properties']['action']['enum']), {'approve', 'deny', 'revoke'})
        self.assertEqual(schema['properties']['reason']['minLength'], 10)

    def test_public_cdn_catalog_api_has_bounded_search_and_measured_status(self):
        search = SPEC['paths']['/v1/cdn/search']['get']
        status = SPEC['paths']['/v1/cdn/status']['get']
        params = {item['name']: item for item in search['parameters']}
        self.assertTrue(params['q']['required'])
        self.assertEqual(params['limit']['schema']['maximum'], 100)
        self.assertIn('200', status['responses'])

if __name__ == '__main__':
    unittest.main()
