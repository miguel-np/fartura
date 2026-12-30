const { writeFile } = require('node:fs/promises');
const { performance } = require('node:perf_hooks');

// Only stable labels, timing and dimensions are written; never URLs or form values.
function stableLabel(value) {
  if (!/^[a-z][a-z0-9-]{0,63}$/.test(value)) throw new Error('Action timing requires a stable label.');
  return value;
}

function createActionTimings(testInfo, workflow, role) {
  stableLabel(workflow);
  stableLabel(role);
  const actions = [];
  return {
    start(action, page) {
      stableLabel(action);
      const viewport = page.viewportSize();
      const started = performance.now();
      let confirmed = false;
      return () => {
        if (confirmed) throw new Error('An action timing may be confirmed only once.');
        confirmed = true;
        actions.push({
          action, durationMs: Math.round((performance.now() - started) * 10) / 10,
          viewportWidth: viewport?.width ?? null, viewportHeight: viewport?.height ?? null,
        });
      };
    },
    async attach() {
      if (actions.length === 0) throw new Error('No confirmed actions were measured.');
      const name = `ux-action-timing-${workflow}.json`;
      const path = testInfo.outputPath(name);
      await writeFile(path, JSON.stringify({ workflow, role, mode: 'confirmed-action-lab', actions }, null, 2));
      await testInfo.attach(name, { path, contentType: 'application/json' });
    },
  };
}

module.exports = { createActionTimings };
