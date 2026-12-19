/* Registers the service worker and powers the "Mobile app" page (install + push). */
(function () {
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () { navigator.serviceWorker.register('/sw.js').catch(function () {}); });
  }
  var deferred = null;
  window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); deferred = e; document.dispatchEvent(new Event('sama:installable')); });
  window.samaPwa = {
    canInstall: function () { return !!deferred; },
    install: function () { if (!deferred) return Promise.resolve(false); deferred.prompt(); return deferred.userChoice.then(function () { deferred = null; return true; }); },
    standalone: function () { return window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true; },
    pushSupported: function () { return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window; },
    b64: function (s) { s = (s + '='.repeat((4 - s.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/'); var r = atob(s), a = new Uint8Array(r.length); for (var i = 0; i < r.length; i++) a[i] = r.charCodeAt(i); return a; },
    current: function () { return navigator.serviceWorker.ready.then(function (reg) { return reg.pushManager.getSubscription(); }); },
    enable: function (publicKey, post) {
      return Notification.requestPermission().then(function (p) {
        if (p !== 'granted') throw new Error('denied');
        return navigator.serviceWorker.ready;
      }).then(function (reg) {
        return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: window.samaPwa.b64(publicKey) });
      }).then(function (sub) { return post('subscribe', sub.toJSON()); });
    },
    disable: function (post) {
      return window.samaPwa.current().then(function (sub) { if (!sub) return null; var j = sub.toJSON(); return sub.unsubscribe().then(function () { return post('unsubscribe', { endpoint: j.endpoint }); }); });
    }
  };
})();
