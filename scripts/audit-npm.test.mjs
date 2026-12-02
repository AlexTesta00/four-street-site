import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { classify } from './audit-npm.mjs';

const advisory = (severity, url = 'https://github.com/advisories/GHSA-test') => ({
  source: 1,
  name: 'pacchetto',
  title: 'Un avviso',
  url,
  severity,
  range: '<=1.0.0',
});

const names = (findings) => findings.map((finding) => finding.name);

describe('classify', () => {
  it('ferma un avviso alto su un pacchetto installato dal progetto', () => {
    const { blocking, tolerated } = classify({
      vulnerabilities: {
        tar: { severity: 'high', via: [advisory('high')], nodes: ['node_modules/tar'] },
      },
    });

    assert.deepEqual(names(blocking), ['tar']);
    assert.deepEqual(tolerated, []);
    assert.deepEqual(blocking[0].advisories, ['https://github.com/advisories/GHSA-test']);
  });

  it("tollera un avviso che sta solo dentro l'npm incluso in semantic-release", () => {
    const { blocking, tolerated } = classify({
      vulnerabilities: {
        tar: {
          severity: 'high',
          via: [advisory('high')],
          nodes: ['node_modules/npm/node_modules/tar'],
        },
        npm: { severity: 'critical', via: [advisory('critical')], nodes: ['node_modules/npm'] },
      },
    });

    assert.deepEqual(blocking, []);
    assert.deepEqual(names(tolerated), ['tar', 'npm']);
    assert.equal(tolerated[1].severity, 'critical');
  });

  it('ferma lo stesso avviso se il pacchetto è installato anche fuori da lì', () => {
    const { blocking } = classify({
      vulnerabilities: {
        tar: {
          severity: 'high',
          via: [advisory('high')],
          nodes: ['node_modules/npm/node_modules/tar', 'node_modules/tar'],
        },
      },
    });

    assert.deepEqual(names(blocking), ['tar']);
  });

  it('non si lascia ingannare da un pacchetto il cui nome comincia per npm', () => {
    const { blocking } = classify({
      vulnerabilities: {
        'npm-run-all2': {
          severity: 'high',
          via: [advisory('high')],
          nodes: ['node_modules/npm-run-all2'],
        },
      },
    });

    assert.deepEqual(names(blocking), ['npm-run-all2']);
  });

  it('lascia passare gli avvisi bassi e medi', () => {
    const { blocking, tolerated } = classify({
      vulnerabilities: {
        minimatch: {
          severity: 'moderate',
          via: [advisory('moderate')],
          nodes: ['node_modules/minimatch'],
        },
        glob: { severity: 'low', via: [advisory('low')], nodes: ['node_modules/glob'] },
      },
    });

    assert.deepEqual(blocking, []);
    assert.deepEqual(tolerated, []);
  });

  it('conta solo gli avvisi propri: chi dipende da un pacchetto con un avviso lo segue', () => {
    const { blocking, tolerated } = classify({
      vulnerabilities: {
        tar: {
          severity: 'high',
          via: [advisory('high')],
          nodes: ['node_modules/npm/node_modules/tar'],
        },
        '@semantic-release/npm': {
          severity: 'high',
          via: ['npm'],
          nodes: ['node_modules/@semantic-release/npm'],
        },
      },
    });

    assert.deepEqual(blocking, []);
    assert.deepEqual(names(tolerated), ['tar']);
  });

  it('ferma un avviso alto anche quando il pacchetto ne ha uno medio insieme', () => {
    const { blocking } = classify({
      vulnerabilities: {
        esbuild: {
          severity: 'high',
          via: [advisory('moderate', 'https://example.test/medio'), advisory('high')],
          nodes: ['node_modules/esbuild'],
        },
      },
    });

    assert.deepEqual(names(blocking), ['esbuild']);
    assert.deepEqual(blocking[0].advisories, ['https://github.com/advisories/GHSA-test']);
  });

  it('ferma un avviso senza percorsi: non si sa dove sta', () => {
    const { blocking } = classify({
      vulnerabilities: { tar: { severity: 'high', via: [advisory('high')], nodes: [] } },
    });

    assert.deepEqual(names(blocking), ['tar']);
  });

  it('non trova nulla in un rapporto senza avvisi', () => {
    assert.deepEqual(classify({ vulnerabilities: {} }), { blocking: [], tolerated: [] });
  });
});
