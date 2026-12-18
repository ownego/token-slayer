import { afterEach, beforeEach, describe, expect, test } from 'vitest';
import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { composerFindings, newFindings, npmFindings, renderReport } from '../../scripts/dependency-audit.js';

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

const finding = (overrides = {}) => ({ name: 'a/b', severity: 'high', links: ['https://example.com/A-1'], ...overrides });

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

  test('lists a link shared by two advisories once', () => {
    const report = { advisories: { 'a/b': [composerAdvisory(), composerAdvisory()] } };

    expect(composerFindings(report)[0].links).toHaveLength(1);
  });

  test('falls back to the advisory id when there is no link', () => {
    const report = { advisories: { 'a/b': [composerAdvisory({ link: null })] } };

    expect(composerFindings(report)[0].links).toEqual(['PKSA-jqyf-y4dp-yn1w']);
  });

  // Composer 2.11 lists malware under `filter` and leaves `advisories` empty.
  test('reports a package on the malware list as critical', () => {
    const report = {
      advisories: [],
      abandoned: [],
      filter: { 'evil/pkg': [{ listName: 'malware', url: 'https://example.com/evil/' }] },
    };

    expect(composerFindings(report)).toEqual([
      { name: 'evil/pkg', severity: 'critical', links: ['https://example.com/evil/'] },
    ]);
  });

  test('merges malware and advisories of the same package', () => {
    const report = {
      advisories: { 'a/b': [composerAdvisory({ severity: 'low', link: 'https://example.com/a' })] },
      filter: { 'a/b': [{ listName: 'malware', url: 'https://example.com/m' }] },
    };

    expect(composerFindings(report)).toEqual([
      { name: 'a/b', severity: 'critical', links: ['https://example.com/a', 'https://example.com/m'] },
    ]);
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

  test('falls back to the advisory number when there is no url', () => {
    const report = { vulnerabilities: { ws: { name: 'ws', via: [npmAdvisory({ url: undefined })] } } };

    expect(npmFindings(report)[0].links).toEqual(['1119108']);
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
          finding({ name: 'a/low', severity: 'low', links: ['https://example.com/PKSA-1'] }),
          finding({ name: 'z/critical', severity: 'critical', links: ['https://example.com/PKSA-2'] }),
        ],
      },
    ]);

    expect(body).toBe([
      '## composer.lock',
      '',
      '| Package | Severity | Advisories |',
      '|---|---|---|',
      '| `z/critical` | critical | [PKSA-2](https://example.com/PKSA-2) |',
      '| `a/low` | low | [PKSA-1](https://example.com/PKSA-1) |',
    ].join('\n'));
  });

  test('separates two affected lock files with a blank line', () => {
    const body = renderReport([
      { label: 'composer.lock', findings: [finding()] },
      { label: 'package-lock.json', findings: [finding()] },
    ]);

    expect(body).toContain('|\n\n## package-lock.json\n\n| Package');
  });

  test('labels a link that ends in a slash, and shows a bare id as text', () => {
    const body = renderReport([
      { label: 'composer.lock', findings: [finding({ links: ['https://example.com/AWS-1/', 'PKSA-9'] })] },
    ]);

    expect(body).toContain('| [AWS-1](https://example.com/AWS-1/), PKSA-9 |');
  });

  // newFindings compares these links, so a shortened list would hide a new advisory.
  test('lists every advisory of a package', () => {
    const links = Array.from({ length: 40 }, (_, i) => `https://example.com/A-${i}`);
    const body = renderReport([{ label: 'composer.lock', findings: [finding({ links })] }]);

    expect(body.match(/\]\(/g)).toHaveLength(40);
  });

  test('keeps the last known rows of a lock file that could not be checked', () => {
    const previous = renderReport([
      { label: 'composer.lock', findings: [finding({ name: 'old/app' })] },
      { label: 'package-lock.json', findings: [finding({ name: 'old-js' })] },
    ]);
    const body = renderReport([
      { label: 'composer.lock', findings: [] },
      { label: 'package-lock.json', findings: null },
    ], previous);

    expect(body).toContain('## package-lock.json\n\nNot checked in the last run.\n\n| Package');
    expect(body).toContain('old-js');
    expect(body).not.toContain('old/app');
  });

  test('names a lock file that could not be checked and has no known rows', () => {
    expect(renderReport([{ label: 'composer.lock', findings: null }])).toBe('## composer.lock\n\nNot checked in the last run.');
  });
});

describe('newFindings', () => {
  const previous = renderReport([{ label: 'composer.lock', findings: [finding({ severity: 'moderate' })] }]);

  test('returns nothing for a package the issue already lists', () => {
    expect(newFindings([{ label: 'composer.lock', findings: [finding({ severity: 'moderate' })] }], previous)).toEqual([]);
  });

  test('returns a package the issue does not list yet', () => {
    const added = finding({ name: 'c/d' });

    expect(newFindings([{ label: 'composer.lock', findings: [finding({ severity: 'moderate' }), added] }], previous))
      .toEqual([{ label: 'composer.lock', findings: [added] }]);
  });

  test('returns a listed package that got more severe', () => {
    expect(newFindings([{ label: 'composer.lock', findings: [finding({ severity: 'critical' })] }], previous)).toHaveLength(1);
  });

  test('returns a listed package that got another advisory of the same severity', () => {
    const links = ['https://example.com/A-1', 'https://example.com/A-2'];

    expect(newFindings([{ label: 'composer.lock', findings: [finding({ severity: 'moderate', links })] }], previous)).toHaveLength(1);
  });

  test('returns nothing when a listed package lost an advisory', () => {
    const links = ['https://example.com/A-1', 'PKSA-2'];
    const longer = renderReport([{ label: 'composer.lock', findings: [finding({ links })] }]);

    expect(newFindings([{ label: 'composer.lock', findings: [finding({ links: ['PKSA-2'] })] }], longer)).toEqual([]);
  });

  test('returns a package known only from another lock file', () => {
    expect(newFindings([{ label: 'package-lock.json', findings: [finding({ severity: 'moderate' })] }], previous)).toHaveLength(1);
  });

  test('reads an issue body saved with Windows line endings', () => {
    const sources = [{ label: 'composer.lock', findings: [finding({ severity: 'moderate' })] }];

    expect(newFindings(sources, previous.replaceAll('\n', '\r\n'))).toEqual([]);
  });

  test('skips a lock file that could not be checked', () => {
    expect(newFindings([{ label: 'composer.lock', findings: null }], '')).toEqual([]);
  });
});

describe('command line', () => {
  const script = join(process.cwd(), 'scripts/dependency-audit.js');
  const affected = JSON.stringify({ advisories: { 'a/b': [composerAdvisory()] } });
  let dir;

  const write = (name, content) => {
    writeFileSync(join(dir, name), content);

    return join(dir, name);
  };
  const read = (name) => readFileSync(join(dir, name), 'utf8');
  const run = (...sources) => spawnSync('node', [script, dir, write('previous.md', ''), ...sources], { encoding: 'utf8' });

  beforeEach(() => {
    dir = mkdtempSync(join(tmpdir(), 'dependency-audit-'));
  });

  afterEach(() => {
    rmSync(dir, { recursive: true, force: true });
  });

  test('writes two empty files when every lock file is clean', () => {
    const result = run(`composer:composer.lock=${write('c.json', '{"advisories":[]}')}`);

    expect(result.status).toBe(0);
    expect(read('report.md')).toBe('');
    expect(read('new.md')).toBe('');
  });

  test('still reports the readable lock files when another audit failed, then exits 1', () => {
    const result = run(
      `composer:composer.lock=${write('c.json', affected)}`,
      `npm:package-lock.json=${write('n.json', '')}`,
    );

    expect(result.status).toBe(1);
    expect(result.stderr).toContain('package-lock.json');
    expect(read('report.md')).toContain('a/b');
    expect(read('report.md')).toContain('Not checked in the last run.');
    expect(read('new.md')).toContain('a/b');
    expect(read('new.md')).not.toContain('package-lock.json');
  });

  test('writes nothing new when the current issue already says it all', () => {
    const source = `composer:composer.lock=${write('c.json', affected)}`;
    run(source);
    const previous = write('issue.md', read('report.md'));
    spawnSync('node', [script, dir, previous, source]);

    expect(read('report.md')).toContain('a/b');
    expect(read('new.md')).toBe('');
  });

  test('leaves no report behind when it is called without sources', () => {
    expect(run().status).toBe(1);
    expect(existsSync(join(dir, 'report.md'))).toBe(false);
  });

  test('runs when it is started through a symlink', () => {
    const link = join(dir, 'link.js');
    symlinkSync(script, link);
    const source = `composer:composer.lock=${write('c.json', affected)}`;

    expect(spawnSync('node', [link, dir, write('previous.md', ''), source]).status).toBe(0);
    expect(read('report.md')).toContain('a/b');
  });
});
