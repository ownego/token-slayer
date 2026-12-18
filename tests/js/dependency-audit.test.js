import { describe, test, expect } from 'vitest';
import { composerFindings, npmFindings, renderReport } from '../../scripts/dependency-audit.js';

const composerAdvisory = (overrides = {}) => ({
  advisoryId: 'PKSA-jqyf-y4dp-yn1w',
  packageName: 'guzzlehttp/guzzle',
  cve: null,
  link: 'https://github.com/guzzle/guzzle/security/advisories/GHSA-jxpx-53gf-mvvw',
  severity: 'high',
  ...overrides,
});

const npmAdvisory = (overrides = {}) => ({
  source: 1119108,
  name: 'ws',
  url: 'https://github.com/advisories/GHSA-58qx-3vcg-4xpx',
  severity: 'moderate',
  ...overrides,
});

describe('composerFindings', () => {
  test('groups the advisories of a package and keeps the worst severity', () => {
    const report = {
      advisories: {
        'guzzlehttp/guzzle': [
          composerAdvisory({ severity: 'low', link: 'https://example.com/a' }),
          composerAdvisory(),
        ],
      },
      abandoned: [],
    };

    expect(composerFindings(report)).toEqual([
      {
        name: 'guzzlehttp/guzzle',
        severity: 'high',
        links: ['https://example.com/a', 'https://github.com/guzzle/guzzle/security/advisories/GHSA-jxpx-53gf-mvvw'],
      },
    ]);
  });

  test('reads the empty array composer prints when nothing is affected', () => {
    expect(composerFindings({ advisories: [], abandoned: [] })).toEqual([]);
  });

  test('reports a missing severity as unknown', () => {
    const report = { advisories: { 'a/b': [composerAdvisory({ severity: null })] } };

    expect(composerFindings(report)[0].severity).toBe('unknown');
  });

  test('reads advisories composer keyed by number', () => {
    const report = { advisories: { 'a/b': { 1: composerAdvisory() } } };

    expect(composerFindings(report)).toHaveLength(1);
  });

  test('refuses output that is not an audit report', () => {
    expect(() => composerFindings({})).toThrow(/composer/);
  });
});

describe('npmFindings', () => {
  test('lists the affected package and leaves out the ones that only depend on it', () => {
    const report = {
      vulnerabilities: {
        ws: { name: 'ws', severity: 'high', via: [npmAdvisory(), npmAdvisory({ severity: 'high', url: 'https://example.com/b' })] },
        'engine.io-client': { name: 'engine.io-client', severity: 'high', via: ['ws'] },
      },
    };

    expect(npmFindings(report)).toEqual([
      { name: 'ws', severity: 'high', links: ['https://github.com/advisories/GHSA-58qx-3vcg-4xpx', 'https://example.com/b'] },
    ]);
  });

  test('refuses the error object npm prints when the registry is unreachable', () => {
    expect(() => npmFindings({ message: 'request failed', error: { summary: '' } })).toThrow(/npm/);
  });
});

describe('renderReport', () => {
  test('returns an empty string when no lock file is affected', () => {
    expect(renderReport([{ label: 'composer.lock', findings: [] }])).toBe('');
  });

  test('lists only the affected lock files, worst package first', () => {
    const body = renderReport([
      { label: 'package-lock.json', findings: [] },
      {
        label: 'composer.lock',
        findings: [
          { name: 'a/low', severity: 'low', links: ['https://example.com/PKSA-1'] },
          { name: 'z/critical', severity: 'critical', links: ['https://example.com/PKSA-2'] },
        ],
      },
    ]);

    expect(body).toContain('composer.lock');
    expect(body).not.toContain('package-lock.json');
    expect(body.indexOf('z/critical')).toBeLessThan(body.indexOf('a/low'));
    expect(body).toContain('| `z/critical` | critical | [PKSA-2](https://example.com/PKSA-2) |');
  });

  test('shortens a long advisory list so the issue stays under the GitHub size limit', () => {
    const links = Array.from({ length: 8 }, (_, i) => `https://example.com/A-${i}`);
    const body = renderReport([{ label: 'composer.lock', findings: [{ name: 'a/b', severity: 'high', links }] }]);

    expect(body).toContain('A-4');
    expect(body).not.toContain('A-5');
    expect(body).toContain('+3 more');
  });
});
