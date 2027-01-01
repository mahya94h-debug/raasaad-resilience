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

    def test_worker_lease_endpoints_use_dedicated_credentials(self):
        claim = SPEC['paths']['/v1/worker/captures/claim']['post']
        complete = SPEC['paths']['/v1/worker/captures/{captureId}/complete']['post']
        fail = SPEC['paths']['/v1/worker/captures/{captureId}/fail']['post']
        for operation in (claim, complete, fail):
            self.assertIn('workerBearer', operation['security'][0])
        self.assertEqual(
            SPEC['components']['schemas'] if False else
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
        self.assertNotIn('workerBearer', SPEC['components']['securitySchemes']['serviceBearer'].get('description', ''))

    def test_source_requires_rights_and_policy(self):
        schema = SPEC['components']['schemas']['SourceCreate']
        self.assertIn('rightsBasis', schema['required'])
        self.assertIn('policyVersion', schema['required'])
        self.assertEqual(set(schema['properties']['rightsBasis']['enum']), {'public_access_policy', 'open_license', 'explicit_authorization'})

    def test_limits_are_bounded(self):
        source = SPEC['components']['schemas']['SourceCreate']['properties']
        self.assertEqual(source['maxRequestsPerMinute']['maximum'], 30)
        self.assertEqual(source['retentionDays']['maximum'], 3650)

if __name__ == '__main__':
    unittest.main()
