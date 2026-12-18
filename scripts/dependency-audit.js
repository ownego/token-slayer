// Turns the JSON of `composer audit` and `npm audit` into one Markdown report.
//
// Usage: node scripts/dependency-audit.js composer:<label>=<json file> npm:<label>=<json file> …
//
// Prints nothing when no lock file is affected. Fails when a file is not an audit report:
// `npm audit` exits 1 both for a vulnerability and for an unreachable registry, so only the
// content tells "affected" from "not checked".

import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';

/** Severities from the least to the most serious. */
const SEVERITIES = ['unknown', 'info', 'low', 'moderate', 'medium', 'high', 'critical'];

/** Advisory links shown per package; GitHub refuses an issue body over 65,536 characters. */
const MAX_LINKS = 5;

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
 * @param {object} report Parsed command output.
 * @return {Array<{name: string, severity: string, links: string[]}>}
 */
export function composerFindings(report) {
  if (typeof report?.advisories !== 'object' || report.advisories === null) {
    throw new Error('Not a composer audit report.');
  }

  return Object.entries(report.advisories).map(([name, advisories]) => toFinding(
    name,
    Object.values(advisories).map(({ severity, link }) => ({ severity, link })),
  ));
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
      advisories.map(({ severity, url }) => ({ severity, link: url })),
    ));
}

/**
 * Renders the Markdown issue body.
 *
 * @param {Array<{label: string, findings: Array<{name: string, severity: string, links: string[]}>}>} sources
 *   Findings per lock file.
 * @return {string} Empty when nothing is affected.
 */
export function renderReport(sources) {
  return sources
    .filter(({ findings }) => findings.length > 0)
    .map(({ label, findings }) => {
      const rows = [...findings]
        .sort((a, b) => SEVERITIES.indexOf(b.severity) - SEVERITIES.indexOf(a.severity))
        .map(({ name, severity, links }) => {
          const shown = links.slice(0, MAX_LINKS).map((link) => `[${link.split('/').pop()}](${link})`);
          const hidden = links.length - shown.length;

          return `| \`${name}\` | ${severity} | ${shown.join(', ')}${hidden > 0 ? `, +${hidden} more` : ''} |`;
        });

      return [`## ${label}`, '', '| Package | Severity | Advisories |', '|---|---|---|', ...rows].join('\n');
    })
    .join('\n\n');
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const readers = { composer: composerFindings, npm: npmFindings };
  const sources = process.argv.slice(2).map((argument) => {
    const [, tool, label, file] = argument.match(/^(composer|npm):(.+)=(.+)$/);

    return { label, findings: readers[tool](JSON.parse(readFileSync(file, 'utf8'))) };
  });

  process.stdout.write(renderReport(sources));
}
