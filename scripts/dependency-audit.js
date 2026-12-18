// Turns the JSON of `composer audit` and `npm audit` into the body of the advisory issue.
//
// Usage: node scripts/dependency-audit.js <output dir> <current issue body file> \
//          composer:<label>=<json file> npm:<label>=<json file> …
//
// Writes two files to the output dir:
//   report.md  the issue body; empty when every lock file was checked and is clean
//   new.md     only what the current issue body does not list yet; empty when nothing is new
//
// Exits 1, after writing both, when a file is not an audit report: `npm audit` exits 1 both for a
// vulnerability and for an unreachable registry, so only the content tells "affected" from "not checked".

import { readFileSync, realpathSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

/** Severities from the least to the most serious. */
const SEVERITIES = ['unknown', 'info', 'low', 'moderate', 'medium', 'high', 'critical'];

/** Header of the table under each lock file. */
const TABLE_HEAD = ['| Package | Severity | Advisories |', '|---|---|---|'];

/**
 * Merges the advisories of one package into a finding.
 *
 * @param {string} name Package name.
 * @param {Array<{severity: ?string, link: string}>} advisories Advisories of that package.
 * @return {{name: string, severity: string, links: string[]}}
 */
function toFinding(name, advisories) {
  const ranks = advisories.map(({ severity }) => Math.max(0, SEVERITIES.indexOf(severity)));

  return {
    name,
    severity: SEVERITIES[Math.max(...ranks)],
    links: [...new Set(advisories.map(({ link }) => link))],
  };
}

/**
 * Reads the affected packages from `composer audit --format=json`.
 *
 * Packages on Packagist's malware list come under `filter`, not under `advisories`.
 *
 * @param {object} report Parsed command output.
 * @return {Array<{name: string, severity: string, links: string[]}>}
 */
export function composerFindings(report) {
  if (typeof report?.advisories !== 'object' || report.advisories === null) {
    throw new Error('Not a composer audit report.');
  }

  const malware = report.filter ?? {};
  const names = new Set([...Object.keys(report.advisories), ...Object.keys(malware)]);

  return [...names].map((name) => toFinding(name, [
    ...Object.values(report.advisories[name] ?? {})
      .map(({ severity, link, advisoryId }) => ({ severity, link: link ?? String(advisoryId) })),
    ...Object.values(malware[name] ?? {})
      .map(({ url, listName }) => ({ severity: 'critical', link: url ?? String(listName) })),
  ]));
}

/**
 * Reads the affected packages from `npm audit --json`.
 *
 * @param {object} report Parsed command output.
 * @return {Array<{name: string, severity: string, links: string[]}>}
 */
export function npmFindings(report) {
  if (typeof report?.vulnerabilities !== 'object' || report.vulnerabilities === null) {
    throw new Error('Not an npm audit report.');
  }

  return Object.values(report.vulnerabilities)
    // A string in `via` names another affected package, which has its own entry.
    .map(({ name, via }) => ({ name, advisories: via.filter((cause) => typeof cause === 'object') }))
    .filter(({ advisories }) => advisories.length > 0)
    .map(({ name, advisories }) => toFinding(
      name,
      advisories.map(({ severity, url, source }) => ({ severity, link: url ?? String(source) })),
    ));
}

/**
 * Reads the table rows of an earlier report back, per lock file.
 *
 * @param {string} body Markdown written by renderReport.
 * @return {Map<string, Array<{name: string, severity: string, links: string[], row: string}>>}
 *   `links` holds them as rendered by renderLink.
 */
function parseReport(body) {
  const sections = new Map();
  let rows = [];

  for (const line of body.split(/\r?\n/)) {
    const heading = line.match(/^## (.+)$/);
    const cells = line.match(/^\| `([^`]+)` \| (\w+) \| (.*) \|$/);

    if (heading) {
      rows = [];
      sections.set(heading[1], rows);
    } else if (cells) {
      rows.push({ name: cells[1], severity: cells[2], links: cells[3].split(', '), row: line });
    }
  }

  return sections;
}

/**
 * Renders one advisory link; an advisory without a link is shown by its id.
 *
 * @param {string} link Advisory URL or id.
 * @return {string}
 */
function renderLink(link) {
  return link.startsWith('http') ? `[${link.split('/').filter(Boolean).pop()}](${link})` : link;
}

/**
 * Renders one finding as a table row.
 *
 * @param {{name: string, severity: string, links: string[]}} finding Affected package.
 * @return {string}
 */
function renderRow({ name, severity, links }) {
  return `| \`${name}\` | ${severity} | ${links.map(renderLink).join(', ')} |`;
}

/**
 * Renders the Markdown issue body.
 *
 * @param {Array<{label: string, findings: ?Array<{name: string, severity: string, links: string[]}>}>} sources
 *   Findings per lock file; null when it could not be checked, which keeps its previous rows.
 * @param {string} previous Issue body of the last run.
 * @return {string} Empty when every lock file was checked and is clean.
 */
export function renderReport(sources, previous = '') {
  const known = parseReport(previous);

  return sources
    .filter(({ findings }) => findings === null || findings.length > 0)
    .map(({ label, findings }) => {
      const rows = findings === null
        ? (known.get(label) ?? []).map(({ row }) => row)
        : [...findings]
          .sort((a, b) => SEVERITIES.indexOf(b.severity) - SEVERITIES.indexOf(a.severity))
          .map(renderRow);

      return [
        `## ${label}`,
        ...(findings === null ? ['Not checked in the last run.'] : []),
        ...(rows.length > 0 ? [[...TABLE_HEAD, ...rows].join('\n')] : []),
      ].join('\n\n');
    })
    .join('\n\n');
}

/**
 * Keeps the packages with something the current issue does not say yet: a package, an advisory or
 * a higher severity.
 *
 * @param {Array<{label: string, findings: ?Array<{name: string, severity: string, links: string[]}>}>} sources
 *   Findings per lock file; null when it could not be checked.
 * @param {string} previous Issue body of the last run.
 * @return {Array<{label: string, findings: Array<{name: string, severity: string, links: string[]}>}>}
 */
export function newFindings(sources, previous) {
  const known = parseReport(previous);

  return sources
    .map(({ label, findings }) => ({
      label,
      findings: (findings ?? []).filter(({ name, severity, links }) => {
        const listed = known.get(label)?.find((row) => row.name === name);

        return !listed
          || SEVERITIES.indexOf(severity) > SEVERITIES.indexOf(listed.severity)
          || links.some((link) => !listed.links.includes(renderLink(link)));
      }),
    }))
    .filter(({ findings }) => findings.length > 0);
}

/**
 * Reads the audit output named by one command-line argument.
 *
 * @param {string} argument `<composer|npm>:<label>=<json file>`.
 * @return {{label: string, findings: ?Array<{name: string, severity: string, links: string[]}>}}
 */
function readSource(argument) {
  const [, tool, label, file] = argument.match(/^(composer|npm):(.+)=(.+)$/);
  const read = tool === 'composer' ? composerFindings : npmFindings;

  try {
    return { label, findings: read(JSON.parse(readFileSync(file, 'utf8'))) };
  } catch (error) {
    console.error(`${label} was not checked: ${error.message}`);
    process.exitCode = 1;

    return { label, findings: null };
  }
}

if (process.argv[1] && import.meta.url === pathToFileURL(realpathSync(process.argv[1])).href) {
  const [outputDir, previousFile, ...args] = process.argv.slice(2);

  if (args.length === 0) {
    throw new Error('Usage: dependency-audit.js <output dir> <current issue body file> <tool>:<label>=<json file> …');
  }

  const previous = readFileSync(previousFile, 'utf8');
  const sources = args.map(readSource);

  writeFileSync(join(outputDir, 'report.md'), renderReport(sources, previous));
  writeFileSync(join(outputDir, 'new.md'), renderReport(newFindings(sources, previous)));
}
