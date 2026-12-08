import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { readContract } from './contract.mjs';

const backend = fileURLToPath(new URL('../backend/', import.meta.url));
const herd = join(process.env.USERPROFILE ?? '', '.config', 'herd', 'bin', 'php85', 'php.exe');
const php = process.env.DIALER_TEST_PHP ?? (existsSync(herd) ? herd : 'php');
const registered = JSON.parse(execFileSync(php, ['artisan', 'route:list', '--json'], {
  cwd: backend, encoding: 'utf8', windowsHide: true,
}));
const { resolved: contract } = await readContract();
const probePaths = new Set(['/api/v1/health', '/api/v1/ready', '/api/v1/openapi.json']);
const sessionStart = new Set(['/api/v1/auth/csrf', '/api/v1/auth/login']);
const voiceDemo = '/api/v1/voice/demo';
const externalSummary = '/api/v1/integration-data/organizations/{organization}/summary';
const verbs = ['get', 'post', 'put', 'patch', 'delete', 'options'];
const coveredScopes = new Set();
const catalog = JSON.parse(readFileSync(new URL('../backend/resources/key-permissions.json', import.meta.url)));
const offeredScopes = catalog.flatMap(group => group.operations.map(op => op.scope).filter(Boolean));
const actual = new Set();
const counts = { public: 0, session: 0, bearer: 0, csrf: 0 };

for (const route of registered.filter(row => row.uri.startsWith('api/v1/'))) {
  const path = '/' + route.uri;
  const item = contract.paths[path];
  const authenticated = route.middleware.some(name => name.endsWith('Authenticate:sanctum'));
  const currentSession = route.middleware.some(name => name.endsWith('RequireCurrentSession') || name === 'identity.session');
  const web = route.middleware.includes('web');
  for (const method of route.method.toLowerCase().split('|').filter(value => value !== 'head')) {
    const key = method.toUpperCase() + ' ' + path;
    const op = item?.[method];
    assert.ok(op, key + ' lacks an OpenAPI operation');
    for (const parameter of [...(item.parameters ?? []), ...(op.parameters ?? [])]) {
      if (parameter.in === 'path' && parameter.schema.type === 'integer') {
        assert.equal(parameter.schema.minimum, 1, key + ' must require positive identifiers');
        assert.equal(parameter.schema.format, 'int64', key + ' must document bounded identifiers');
        assert.ok(op.responses['404'], key + ' lacks the invalid resource response');
      }
      if (parameter.in === 'query' && parameter.name === 'page') {
        assert.equal(parameter.schema.maximum, 1000000, key + ' must bound the page offset');
      }
      if (method !== 'get') assert.notEqual(parameter.in, 'query', key + ' must use body input');
    }
    const body = op.requestBody?.content?.['application/json']?.schema?.properties;
    if (body?.page) assert.equal(body.page.maximum, 1000000, key + ' must bound the page offset');
    actual.add(key);
    const security = op.security ?? contract.security ?? [];
    if (probePaths.has(path) || sessionStart.has(path)) {
      assert.equal(authenticated, false, key + ' has an unexpected auth middleware');
      assert.deepEqual(security, [], key + ' incorrectly requires credentials');
      assert.equal(web, sessionStart.has(path), key + ' has an unexpected session boundary');
      if (path.endsWith('/auth/login')) {
        assert.ok(route.middleware.some(name => name.endsWith('ThrottleRequests:identity-login')), key + ' lacks throttling');
        assert.ok(op.responses['429'], key + ' lacks its throttled response');
      }
      counts.public++;
    } else if (path === voiceDemo) {
      assert.ok(!authenticated && !web, key + ' is a public voice endpoint without a session');
      assert.deepEqual(security, [], key + ' incorrectly requires credentials');
      assert.ok(route.middleware.some(name => name.includes('ThrottleRequests')), key + ' lacks throttling');
      assert.ok(op.responses['429'], key + ' lacks its throttled response');
      counts.public++;
    } else if (path === externalSummary) {
      assert.equal(method, 'get');
      assert.ok(authenticated && !web && !currentSession, key + ' must use stateless Sanctum');
      assert.deepEqual(security, [{ TenantClientToken: [] }], key + ' lacks its bearer contract');
      counts.bearer++;
    } else if (path.startsWith('/api/v1/call-control/')) {
      assert.ok(authenticated && !web && !currentSession, key + ' must use stateless Sanctum');
      assert.deepEqual(security,[{TenantClientToken:[]},{ClientKeyHeader:[]}]);
      const scope = op['x-key-permission'];
      assert.ok(offeredScopes.includes(scope) && route.middleware.some(m=>m.includes('RequireKeyOperation:'+scope+',')), key+' scope mismatch');
      coveredScopes.add(scope);
      counts.bearer++;
    } else {
      assert.ok(authenticated && web && currentSession, key + ' must enforce authenticated current sessions');
      assert.deepEqual(security, [{ WorkspaceSession: [] }], key + ' lacks its session contract');
      counts.session++;
    }
    if (authenticated) assert.ok(op.responses['401'], key + ' lacks its unauthenticated response');
    if (path.includes('/organizations') || path.includes('/identity/')) {
      assert.ok(op.responses['403'], key + ' lacks its permission failure');
    }
    if (web && ['post','patch','put','delete'].includes(method)) {
      const parameters = [...(item.parameters ?? []), ...(op.parameters ?? [])];
      assert.ok(parameters.some(param => param.in === 'header' && param.name.toLowerCase() === 'x-xsrf-token' && param.required), key + ' lacks its required CSRF header');
      assert.ok(op.responses['419'], key + ' lacks its CSRF failure');
      counts.csrf++;
    }
  }
}
for (const [path, item] of Object.entries(contract.paths)) {
  for (const method of verbs.filter(value => item[value])) {
    const key = method.toUpperCase() + ' ' + path;
    assert.ok(actual.has(key), key + ' is documented but not registered');
  }
}
assert.deepEqual([...coveredScopes].sort(), offeredScopes.sort(), 'Every available key permission must have an enforced route');
console.log('Verified ' + actual.size + ' Laravel/OpenAPI operations: ' + counts.public + ' public/auth-bootstrap, ' + counts.session + ' cookie-protected, ' + counts.bearer + ' key-authenticated and ' + counts.csrf + ' CSRF-protected writes.');
