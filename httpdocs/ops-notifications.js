self.addEventListener('notificationclick', event => {
    event.notification.close();
    const dashboard = new URL('acars#messages-dashboard', self.registration.scope);
    event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(clients => {
        const existing = clients.find(client => client.url === dashboard.href);
        return existing ? existing.focus() : self.clients.openWindow(dashboard.href);
    }));
});
