(() => {
  const completedCapabilities = new Set([
    'Authentication',
    'Workspaces',
    'People & teams',
    'Permissions',
    'Laravel REST API',
    'MySQL data layer',
    'Projects',
    'Tasks & subtasks',
    'Flexible views',
    'People & teams',
    'Permissions',
    'Comments & mentions',
    'Files & activity',
    'Inbox',
    'Live collaboration',
    'Status & messages',
    'Mail & real-time',
    'Timeline & dependency',
    'Custom workflows',
    'Workload',
    'Direct messages',
    'Dashboards',
    'Reporting',
    'Portfolios & goals',
    'Automation rules',
    'Queue & scheduler',
    'Private storage',
  ]);
  const completedReleases = {
    'Release 0': 'October 11, 2026',
    'Release 1': 'October 11, 2026',
    'Release 2': 'October 11, 2026',
    'Release 3': 'December 3, 2026',
  };
  const inProgressRelease = null;

  function addSummary() {
    if (document.querySelector('.completion-summary')) return;

    const target = document.querySelector('.flow-toolbar, .legend, .controls, .flowchart, .hero');
    if (!target) return;

    const summary = document.createElement('div');
    summary.className = 'completion-summary';
    summary.innerHTML = `
      <strong>✓ Releases 0, 1, 2, and 3 complete</strong>
      <span>${completedCapabilities.size} roadmap capabilities + platform admin, direct messaging, saved views, CSV import/export and real-time sync delivered · ${completedReleases['Release 3']}</span>
    `;
    target.insertAdjacentElement('afterend', summary);
    summary.insertAdjacentHTML('beforeend', '<span>Next: Release 4 · Enterprise</span>');
  }

  function markCapabilities() {
    document.querySelectorAll('.flow-node').forEach((card) => {
      const title = card.querySelector('strong')?.textContent?.trim();
      if (!completedCapabilities.has(title) || card.classList.contains('completed')) return;

      card.classList.add('completed');
      const marker = card.querySelector('.phase-dot');
      if (marker) {
        marker.outerHTML = '<span class="completion-badge" aria-label="Complete">✓ Complete</span>';
      }
    });
  }

  function markRelease() {
    document.querySelectorAll('.release').forEach((card) => {
      const label = card.querySelector('span')?.textContent?.trim();
      const completedOn = completedReleases[label];
      if (!completedOn || card.classList.contains('completed')) return;

      card.classList.add('completed');
      const labelElement = card.querySelector('span');
      if (labelElement) {
        const row = document.createElement('div');
        row.className = 'release-completion';
        labelElement.before(row);
        row.append(labelElement);
        row.insertAdjacentHTML('beforeend', '<span class="completion-badge">✓ Complete</span>');
      }

      const date = document.createElement('small');
      date.className = 'completion-date';
      date.textContent = `Completed ${completedOn}`;
      card.append(date);
    });
  }

  function markInProgress() {
    if (!inProgressRelease) return;

    document.querySelectorAll('.release').forEach((card) => {
      const label = card.querySelector('span')?.textContent?.trim();
      if (label !== inProgressRelease.label || card.classList.contains('in-progress')) return;

      card.classList.add('in-progress');
      const labelElement = card.querySelector('span');
      if (!labelElement) return;

      const row = document.createElement('div');
      row.className = 'release-completion';
      labelElement.before(row);
      row.append(labelElement);
      row.insertAdjacentHTML('beforeend', '<span class="progress-badge">In progress</span>');

      const date = document.createElement('small');
      date.className = 'completion-date';
      date.textContent = `Started ${inProgressRelease.started}`;
      card.append(date);
    });
  }

  function updateTracking() {
    addSummary();
    markCapabilities();
    markRelease();
    markInProgress();
  }

  updateTracking();
  new MutationObserver(updateTracking).observe(document.body, { childList: true, subtree: true });
})();
