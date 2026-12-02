// L'audit dei pacchetti npm della CI: ferma gli avvisi alti e critici, tranne quelli che stanno solo
// dentro l'npm incluso in semantic-release.
//
//   node scripts/audit-npm.mjs
//
// Legge package-lock.json con "npm audit --json": non serve installare nulla.
//
// Perché l'eccezione: @semantic-release/npm porta con sé una copia intera di npm (node_modules/npm) con le
// sue dipendenze già dentro il pacchetto. Non le aggiorna né Renovate né "overrides" di package.json: si
// correggono solo quando esce un npm nuovo. Il sito non pubblica nulla su npm: .releaserc.json non usa
// quel plugin, e quella copia di npm nella CI non parte mai. Un avviso lì dentro non deve fermare un
// deploy; resta scritto nel log, e sparisce da solo con il prossimo aggiornamento di semantic-release.
// Lo stesso avviso su un pacchetto installato anche fuori da node_modules/npm ferma la CI come gli altri.

import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

/** La copia di npm inclusa in @semantic-release/npm, con tutto quello che ha dentro. */
const BUNDLED_NPM = 'node_modules/npm';

const BLOCKING = new Set(['high', 'critical']);

/**
 * Divide gli avvisi alti e critici di un rapporto di "npm audit --json" fra quelli che fermano la CI e quelli
 * tollerati (solo dentro l'npm incluso). Conta solo i pacchetti con un avviso loro: quelli segnati perché
 * dipendono da un pacchetto con un avviso seguono la sorte di quello.
 *
 * @param {{ vulnerabilities?: Record<string, { severity: string, via: unknown[], nodes: string[] }> }} report
 * @returns {{ blocking: Finding[], tolerated: Finding[] }}
 *
 * @typedef {{ name: string, severity: string, nodes: string[], advisories: string[] }} Finding
 */
export function classify(report) {
  const blocking = [];
  const tolerated = [];

  for (const [name, entry] of Object.entries(report.vulnerabilities ?? {})) {
    const advisories = entry.via.filter(
      (via) => typeof via === 'object' && via !== null && BLOCKING.has(via.severity),
    );
    if (advisories.length === 0) {
      continue;
    }

    const finding = {
      name,
      severity: advisories.some((via) => via.severity === 'critical') ? 'critical' : 'high',
      nodes: entry.nodes,
      advisories: advisories.map((via) => via.url ?? via.title ?? String(via.source)),
    };
    // Senza percorsi non si sa dove sta: ferma.
    const onlyBundled = entry.nodes.length > 0 && entry.nodes.every(isBundled);
    (onlyBundled ? tolerated : blocking).push(finding);
  }

  return { blocking, tolerated };
}

/** @param {string} node il percorso di un pacchetto installato, come in package-lock.json */
function isBundled(node) {
  return node === BUNDLED_NPM || node.startsWith(`${BUNDLED_NPM}/`);
}

/** @param {Finding} finding */
function describe(finding) {
  return [
    `  ${finding.name} (${finding.severity}): ${finding.nodes.join(', ')}`,
    ...finding.advisories.map((advisory) => `    ${advisory}`),
  ].join('\n');
}

function main() {
  const audit = spawnSync('npm', ['audit', '--json'], {
    cwd: fileURLToPath(new URL('..', import.meta.url)),
    encoding: 'utf8',
    maxBuffer: 64 * 1024 * 1024,
    // Su Windows npm è un file .cmd: serve la shell.
    shell: process.platform === 'win32',
  });

  let report;
  try {
    report = JSON.parse(audit.stdout);
  } catch {
    report = null;
  }
  // npm audit esce con 1 quando trova avvisi: è il rapporto a dire se la domanda è riuscita.
  if (report === null || typeof report.vulnerabilities !== 'object' || report.error !== undefined) {
    console.error('audit-npm: npm audit non ha dato un rapporto leggibile.');
    console.error(audit.stderr || audit.stdout || String(audit.error ?? ''));
    process.exit(2);
  }

  const { blocking, tolerated } = classify(report);

  if (tolerated.length > 0) {
    console.log(
      `audit-npm: ${tolerated.length} avvisi alti o critici solo nell'npm incluso in semantic-release (tollerati):`,
    );
    console.log(tolerated.map(describe).join('\n'));
  }
  if (blocking.length > 0) {
    console.error(`audit-npm: ${blocking.length} avvisi alti o critici da correggere:`);
    console.error(blocking.map(describe).join('\n'));
    process.exit(1);
  }

  console.log('audit-npm: nessun avviso alto o critico da correggere.');
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  main();
}
