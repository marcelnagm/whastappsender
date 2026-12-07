{{-- Progressive accessibility: gives a spoken name to icon-only buttons/links and to fields without a label, and hides decorative icons from screen readers.
     Runs on load and on every DOM change (chat, modals and tables are drawn by scripts). Anything that already has a name is left alone. --}}
<script>
(function () {
  const L = @js([
    'bi-trash' => __('Delete'), 'bi-trash3' => __('Delete'), 'bi-pencil' => __('Edit'), 'bi-pencil-square' => __('Edit'), 'bi-eye' => __('View'),
    'bi-plus' => __('Add'), 'bi-plus-lg' => __('Add'), 'bi-plus-circle' => __('Add'), 'bi-x' => __('Close'), 'bi-x-lg' => __('Close'), 'bi-x-circle' => __('Close'),
    'bi-download' => __('Download'), 'bi-upload' => __('Upload'), 'bi-send' => __('Send'), 'bi-search' => __('Search'), 'bi-gear' => __('Settings'),
    'bi-clipboard' => __('Copy'), 'bi-files' => __('Copy'), 'bi-arrow-repeat' => __('Refresh'), 'bi-arrow-clockwise' => __('Refresh'),
    'bi-three-dots' => __('More actions'), 'bi-three-dots-vertical' => __('More actions'), 'bi-check' => __('Confirm'), 'bi-check-lg' => __('Confirm'),
    'bi-pause' => __('Pause'), 'bi-play' => __('Start'), 'bi-stop' => __('Stop'), 'bi-link-45deg' => __('Link'), 'bi-share' => __('Share'),
    'bi-printer' => __('Print'), 'bi-archive' => __('Archive'), 'bi-box-arrow-up-right' => __('Open'), 'bi-arrow-left' => __('Back'),
    'bi-info-circle' => __('Details'), 'bi-funnel' => __('Filter'), 'bi-reply' => __('Reply'),
  ]);
  const skip = 'input[type=hidden],input[type=submit],input[type=button],input[type=reset],input[type=image]';
  const human = s => String(s || '').replace(/\[\]$/, '').replace(/[_\-\[\]]+/g, ' ').trim();

  function run(root) {
    root.querySelectorAll('a, button').forEach(el => {
      if (el.hasAttribute('aria-label') || el.hasAttribute('aria-labelledby') || el.getAttribute('title') || el.textContent.trim()) return;
      const icon = el.querySelector('i[class*="bi-"]');
      if (!icon) return;
      for (const c of icon.classList) { if (L[c]) { el.setAttribute('aria-label', L[c]); break; } }
    });
    root.querySelectorAll('input, select, textarea').forEach(el => {
      if (el.matches(skip) || el.hasAttribute('aria-label') || el.hasAttribute('aria-labelledby') || (el.labels && el.labels.length)) return;
      const t = el.getAttribute('placeholder') || el.getAttribute('title') || human(el.getAttribute('name'));
      if (t) el.setAttribute('aria-label', t);
    });
    root.querySelectorAll('i[class*="bi-"]:not([aria-hidden]), i.fa:not([aria-hidden])').forEach(i => i.setAttribute('aria-hidden', 'true'));
    root.querySelectorAll('img:not([alt])').forEach(i => i.setAttribute('alt', i.getAttribute('title') || ''));
  }

  const start = () => {
    run(document);
    let queued = false;
    new MutationObserver(() => { if (queued) return; queued = true; requestAnimationFrame(() => { queued = false; run(document); }); })
      .observe(document.body, { childList: true, subtree: true });
  };
  document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start) : start();
})();
</script>
