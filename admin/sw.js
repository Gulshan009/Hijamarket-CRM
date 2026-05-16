// No-op service worker — self-unregisters to clean up any previous registration
self.addEventListener('install', function() { self.skipWaiting(); });
self.addEventListener('activate', function(e) {
    e.waitUntil(
        self.registration.unregister().then(function() {
            return self.clients.matchAll();
        }).then(function(clients) {
            clients.forEach(function(c) { c.navigate(c.url); });
        })
    );
});
