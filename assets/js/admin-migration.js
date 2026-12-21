(function () {
  "use strict";

  const cfg = window.PEYVAST_AUTH_ADMIN || {};
  const $ = (selector, root = document) =>
    root?.querySelector?.(selector) || null;
  const restBase = () => String(cfg.rest || "").replace(/\/$/, "");

  async function post(path, data = {}) {
    const response = await fetch(`${restBase()}/${path}`, {
      method: "POST",
      credentials: "same-origin",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        "X-WP-Nonce": cfg.rest_nonce || "",
      },
      body: JSON.stringify(Object.assign({}, data, { nonce: cfg.nonce || "" })),
    });
    const result = await response.json();
    if (!result.success)
      throw new Error(
        result.data?.message || "The request could not be completed.",
      );
    return result.data || {};
  }

  function hasIssues(status) {
    return Number(status?.conflict || 0) > 0 || Number(status?.failed || 0) > 0;
  }

  function statusClass(status) {
    const value = typeof status === "string" ? status : status?.status;
    if (value === "running") return "is-loading";
    if (value === "paused" || value === "cancelled" || value === "needs_review") return "is-warning";
    if (value === "busy") return "is-info";
    if (value === "failed") return "is-error";
    if (value === "completed") return hasIssues(status) ? "is-warning" : "is-success";
    return "is-info";
  }

  function resultClass(status) {
    if (status?.status === "running") return "is-loading";
    if (status?.status === "paused" || status?.status === "cancelled") return "is-warning";
    if (status?.status === "failed") return "is-error";
    if (status?.status === "completed" && hasIssues(status)) return "is-warning";
    if (status?.status === "completed") return "is-success";
    return "";
  }

  function formatDuration(seconds) {
    const total = Math.max(0, Math.floor(Number(seconds || 0)));
    const hrs = Math.floor(total / 3600);
    const mins = Math.floor((total % 3600) / 60);
    const secs = total % 60;
    const pad = (n) => String(n).padStart(2, "0");
    return hrs > 0 ? `${hrs}:${pad(mins)}:${pad(secs)}` : `${pad(mins)}:${pad(secs)}`;
  }

  function migrationText(status) {
    if (status.status === "needs_review")
      return (
        cfg.migrationNeedsReview ||
        "Review the configured phone source before starting Batch Migration."
      );
    if (status.status === "busy")
      return (
        cfg.migrationBusy ||
        "Another Batch Migration is already running. Please wait for it to finish."
      );
    if (status.status === "running")
      return `${Number(status.processed || 0)} / ${Number(status.total || 0)} processed — ` +
        (cfg.migrating || "Batch Migration is running…");
    if (status.status === "paused") {
      const processed = String(Number(status.processed || 0));
      const total = String(Number(status.total || 0));
      const remaining = Number(status.pause_remaining || 0);
      if (remaining > 0) {
        const template =
          cfg.migrationPausedTimed ||
          "Batch Migration is paused (%1$d / %2$d processed). Auto-resumes in %3$s.";
        return String(template)
          .replace("%1$d", processed)
          .replace("%2$d", total)
          .replace("%3$s", formatDuration(remaining));
      }
      const template =
        cfg.migrationPaused ||
        "Batch Migration is paused (%1$d / %2$d processed) until resumed.";
      return String(template).replace("%1$d", processed).replace("%2$d", total);
    }
    if (status.status === "cancelled") {
      const template =
        cfg.migrationCancelled ||
        "Batch Migration was cancelled (%1$d / %2$d processed; %3$d migrated). Processed data was kept.";
      return String(template)
        .replace("%1$d", String(Number(status.processed || 0)))
        .replace("%2$d", String(Number(status.total || 0)))
        .replace("%3$d", String(Number(status.migrated || 0)));
    }
    if (status.status === "failed")
      return cfg.migrationError || "Mobile number migration failed. Please review the logs.";
    if (status.status === "completed" && hasIssues(status))
      return (
        formatIssuesMessage(Number(status.conflict || 0), Number(status.failed || 0))
      );
    if (status.status === "completed")
      return cfg.migrationCompleted || "Batch Migration completed successfully.";
    return cfg.migrationNotStarted || "No Batch Migration has been started.";
  }

  function formatIssuesMessage(conflicts, failures) {
    const template = cfg.migrationCompletedWithIssues ||
      "Batch Migration completed with %1$d conflicts and %2$d failed records.";
    return String(template).replace("%1$d", String(conflicts)).replace("%2$d", String(failures));
  }

  // Dependency-free presentation API so the state mapping stays testable without a DOM.
  window.PEYVAST_AUTH_MIGRATION_UI = Object.freeze({ statusClass, resultClass, migrationText });

  const ANIMATION_MS = 160;
  let initialized = false;
  const animationTimers = new WeakMap();
  let lifecycle = 0;
  let pollTimer = 0;
  let pauseTimer = 0;
  const nextFrame = window.requestAnimationFrame || ((callback) => window.setTimeout(callback, 0));

  function animatedVisibility(element, visible) {
    if (!element) return;
    const existing = animationTimers.get(element);
    if (existing) window.clearTimeout(existing);

    if (visible) {
      element.hidden = false;
      element.classList.remove('is-exiting');
      element.classList.remove('is-visible');
      nextFrame(() => {
        if (!element.hidden) element.classList.add('is-visible');
      });
      return;
    }

    if (element.hidden) return;
    element.classList.remove('is-visible');
    element.classList.add('is-exiting');
    const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    const timer = window.setTimeout(() => {
      element.hidden = true;
      element.classList.remove('is-exiting');
      animationTimers.delete(element);
    }, reduced ? 1 : ANIMATION_MS);
    animationTimers.set(element, timer);
  }

  function migrationRoot() {
    return document.querySelector('[data-peyvast-auth-migration-box="default"]');
  }

  function notice(root = migrationRoot()) {
    return $('[data-peyvast-auth-migration-notice="default"]', root || document);
  }

  function clearTimers() {
    if (pollTimer) {
      window.clearTimeout(pollTimer);
      pollTimer = 0;
    }
    if (pauseTimer) {
      window.clearTimeout(pauseTimer);
      pauseTimer = 0;
    }
  }

  function syncPauseUnitInput(root = migrationRoot()) {
    const unit = $('[data-peyvast-auth-migration-pause-unit]', root);
    const val = $('[data-peyvast-auth-migration-pause-value]', root);
    if (!unit || !val) return;
    const manual = unit.value === 'manual';
    val.hidden = manual;
    val.disabled = manual;
  }

  function selectedPauseSeconds(root = migrationRoot()) {
    const unit = $('[data-peyvast-auth-migration-pause-unit]', root)?.value || 'minutes';
    if (unit === 'manual') return 0;
    const raw = Number($('[data-peyvast-auth-migration-pause-value]', root)?.value || 0);
    if (!Number.isFinite(raw) || raw <= 0) return 0;
    const mult = unit === 'hours' ? 3600 : unit === 'seconds' ? 1 : 60;
    return Math.max(1, Math.min(2592000, Math.round(raw * mult)));
  }

  function renderStatus(status, root = migrationRoot()) {
    if (!root) return;
    if (pauseTimer) {
      window.clearTimeout(pauseTimer);
      pauseTimer = 0;
    }
    const isRunning = status?.status === 'running';
    const isPaused = status?.status === 'paused';
    const runBtn = $('[data-peyvast-auth-migrate-user]', root);
    const pauseGroup = $('[data-peyvast-auth-migration-pause-group]', root);
    const resumeBtn = $('[data-peyvast-auth-migration-resume]', root);
    const cancelBtn = $('[data-peyvast-auth-migration-cancel]', root);
    if (runBtn) {
      runBtn.hidden = isRunning || isPaused;
      runBtn.disabled = isRunning || isPaused;
    }
    if (pauseGroup) pauseGroup.hidden = !isRunning;
    if (resumeBtn) resumeBtn.hidden = !isPaused;
    if (cancelBtn) cancelBtn.hidden = !(isRunning || isPaused);
    syncPauseUnitInput(root);

    const n = notice(root);
    const counters = $('[data-peyvast-auth-migration-counters]', root);
    if (counters) {
      ['processed','migrated','already_current','missing','invalid','conflict','failed','skipped'].forEach((key) => {
        const node = counters.querySelector(`[data-counter="${key}"]`);
        if (node) node.textContent = String(Number(status?.[key] || 0));
      });
      animatedVisibility(counters, !!status?.id);
    }
    if (n) {
      const wasHidden = n.hidden;
      const shouldShowNotice =
        status.status !== 'idle' &&
        !(status.has_notice === false && ['needs_review', 'completed', 'failed', 'cancelled'].includes(status.status));
      animatedVisibility(n, shouldShowNotice);
      n.classList.remove('is-loading', 'is-success', 'is-warning', 'is-error', 'is-info');
      n.classList.add(statusClass(status));
      const message = n.querySelector('[data-peyvast-auth-migration-message]');
      if (message) message.textContent = migrationText(status);
      const close = n.querySelector('[data-peyvast-auth-migration-close]');
      if (close) close.hidden = isRunning || isPaused || status.status === 'busy' || status.status === 'idle';
      const icons = n.querySelectorAll('[data-peyvast-auth-migration-icon]');
      const iconState = statusClass(status).replace('is-', '');
      icons.forEach((icon) => { icon.hidden = icon.getAttribute('data-peyvast-auth-migration-icon') !== iconState; });
      const isAlert = status.status === 'failed';
      n.setAttribute('role', isAlert ? 'alert' : 'status');
      n.setAttribute('aria-live', isAlert ? 'assertive' : 'polite');
      if (isRunning && Number(status.total || 0) > 0) n.setAttribute('aria-busy', 'true');
      else n.removeAttribute('aria-busy');
      if (wasHidden && !n.hidden && ['completed', 'failed', 'cancelled', 'needs_review'].includes(status.status)) {
        n.focus({ preventScroll: true });
      }
    }
    const progress = $('[data-peyvast-auth-migration-progress]', root);
    if (progress) {
      const total = Math.max(0, Number(status?.total || 0));
      const processed = Math.min(total, Math.max(0, Number(status?.processed || 0)));
      animatedVisibility(progress, (isRunning || isPaused) && total > 0);
      if (total > 0) {
        progress.setAttribute('aria-valuemax', String(total));
        progress.setAttribute('aria-valuenow', String(processed));
        progress.style.setProperty('--peyvast-auth-progress', `${Math.round((processed / total) * 100)}%`);
      }
    }
    if (isPaused && Number(status?.pause_remaining || 0) > 0) {
      const token = lifecycle;
      pauseTimer = window.setTimeout(async () => {
        if (token !== lifecycle) return;
        const nextRemaining = Math.max(0, Number(status.pause_remaining) - 1);
        if (nextRemaining > 0) {
          renderStatus(Object.assign({}, status, { pause_remaining: nextRemaining }), root);
          return;
        }
        try {
          const fresh = await getStatus();
          if (token !== lifecycle) return;
          renderStatus(fresh, root);
          if (fresh.status === 'running') poll(token, root).catch(() => {});
        } catch (_) {}
      }, 1000);
    }
  }

  async function getStatus() {
    const data = await post('migration-status');
    return data.migration_status || {};
  }

  async function dismiss(button, root) {
    if (!button || button.disabled) return;
    button.disabled = true;
    const token = ++lifecycle;
    clearTimers();

    // Reset presentation immediately; the server reset is authoritative but must not be awaited.
    renderStatus({ status: 'idle', has_notice: false }, root);

    try {
      const data = await post('migration-notice');
      if (token !== lifecycle) return;
      // Keep the client and persisted lifecycle in sync after dismissal.
      renderStatus(data.migration_status || { status: 'idle', has_notice: false }, root);
    } catch (error) {
      if (token !== lifecycle) return;
      renderStatus({ status: 'failed', has_notice: true }, root);
      const n = notice(root);
      const message = n?.querySelector('[data-peyvast-auth-migration-message]');
      if (message) message.textContent = cfg.migrationDismissError || 'The migration notice could not be closed. Please try again.';
    } finally {
      button.disabled = false;
    }
  }

  async function poll(token, root) {
    while (token === lifecycle) {
      const status = await getStatus();
      if (token !== lifecycle) return { status: 'idle', canceled: true };
      renderStatus(status, root);
      if (status.status !== 'running') return status;
      await new Promise((resolve) => {
        pollTimer = window.setTimeout(resolve, 1200);
      });
    }
    return { status: 'idle', canceled: true };
  }

  async function run(button, root) {
    if (!button || button.disabled) return;
    if (!window.confirm(cfg.migrationBackupConfirm || 'Confirm that you have a current database backup before starting.')) return;
    button.disabled = true;
    try {
      clearTimers();
      const token = ++lifecycle;
      const data = await post('migrate-user-phone');
      if (token !== lifecycle) return;
      const status = data.migration_status || {};
      renderStatus(status, root);
      if (status.status === 'running') await poll(token, root);
    } catch (error) {
      renderStatus({ status: 'failed', has_notice: true }, root);
      const n = notice(root);
      const message = n?.querySelector('[data-peyvast-auth-migration-message]');
      if (message) message.textContent = error.message || cfg.migrationError || 'Migration failed.';
    } finally {
      button.disabled = false;
    }
  }

  async function pauseJob(button, root) {
    if (!button || button.disabled) return;
    button.disabled = true;
    try {
      clearTimers();
      const token = ++lifecycle;
      const data = await post('migration-pause', { duration_seconds: selectedPauseSeconds(root) });
      if (token !== lifecycle) return;
      renderStatus(data.migration_status || {}, root);
    } catch (error) {
      const n = notice(root);
      const message = n?.querySelector('[data-peyvast-auth-migration-message]');
      if (message && error?.message) message.textContent = error.message;
    } finally {
      button.disabled = false;
    }
  }

  async function resumeJob(button, root) {
    if (!button || button.disabled) return;
    button.disabled = true;
    try {
      clearTimers();
      const token = ++lifecycle;
      const data = await post('migration-resume');
      if (token !== lifecycle) return;
      const status = data.migration_status || {};
      renderStatus(status, root);
      if (status.status === 'running') await poll(token, root);
    } catch (error) {
      renderStatus({ status: 'failed', has_notice: true }, root);
      const n = notice(root);
      const message = n?.querySelector('[data-peyvast-auth-migration-message]');
      if (message) message.textContent = error.message || cfg.migrationError || 'Migration resume failed.';
    } finally {
      button.disabled = false;
    }
  }

  async function cancelJob(button, root) {
    if (!button || button.disabled) return;
    if (!window.confirm(cfg.migrationCancelConfirm || 'Cancel the active Batch Migration? Already migrated users will be kept.')) return;
    button.disabled = true;
    try {
      clearTimers();
      const token = ++lifecycle;
      const data = await post('migration-cancel');
      if (token !== lifecycle) return;
      renderStatus(data.migration_status || {}, root);
    } catch (error) {
      const n = notice(root);
      const message = n?.querySelector('[data-peyvast-auth-migration-message]');
      if (message && error?.message) message.textContent = error.message;
    } finally {
      button.disabled = false;
    }
  }

  function init() {
    if (initialized) return;
    initialized = true;

    // Delegate from document: settings tab panels may be hidden or re-rendered without a reload.
    document.addEventListener('click', (event) => {
      const target = event.target?.closest?.('[data-peyvast-auth-migrate-user], [data-peyvast-auth-migration-pause], [data-peyvast-auth-migration-resume], [data-peyvast-auth-migration-cancel], [data-peyvast-auth-migration-close]');
      if (!target) return;
      const root = target.closest('[data-peyvast-auth-migration-box="default"]');
      if (!root) return;
      event.preventDefault();
      if (target.matches('[data-peyvast-auth-migrate-user]')) run(target, root);
      else if (target.matches('[data-peyvast-auth-migration-pause]')) pauseJob(target, root);
      else if (target.matches('[data-peyvast-auth-migration-resume]')) resumeJob(target, root);
      else if (target.matches('[data-peyvast-auth-migration-cancel]')) cancelJob(target, root);
      else dismiss(target, root);
    });

    document.addEventListener('change', (event) => {
      const unit = event.target?.closest?.('[data-peyvast-auth-migration-pause-unit]');
      if (!unit) return;
      const root = unit.closest('[data-peyvast-auth-migration-box="default"]');
      if (root) syncPauseUnitInput(root);
    });

    const root = migrationRoot();
    if (root) {
      getStatus().then((status) => {
        if (lifecycle !== 0) return;
        renderStatus(status, root);
        if (status?.status === 'running') poll(lifecycle, root).catch(() => {});
      }).catch(() => {});
    }
  }

  if (document.readyState === "loading")
    document.addEventListener("DOMContentLoaded", init, { once: true });
  else init();
})();
