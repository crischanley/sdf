<?php
require_once __DIR__ . '/../config/notifications.php';
sdf_ensure_notifications_schema($conn);
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$studentNotificationItems = sdf_get_user_notifications($conn, (int)($_SESSION['user']['user_id'] ?? 0));
$studentNotificationUnreadCount = count(array_filter($studentNotificationItems, static fn($item) => empty($item['is_read'])));
?>
<style>
    #studentNotificationsGlobal { position: relative; margin-left: auto; z-index: 70000; flex: 0 0 auto; }
    #studentNotificationsGlobal .notification-bell { position: relative; display: grid; place-items: center; width: 58px; height: 58px; padding: 0; border: 0 !important; border-radius: 50% !important; background: #f4a51c !important; color: #8f1019 !important; cursor: pointer; transition: background .15s ease, transform .15s ease; }
    #studentNotificationsGlobal .notification-bell:hover { background: #ffb938 !important; transform: scale(1.06); }
    #studentNotificationsGlobal .notification-bell:active { transform: scale(.96); }
    #studentNotificationsGlobal .notification-bell:focus-visible { outline: 3px solid #8f1019; outline-offset: 3px; }
    #studentNotificationsGlobal .notification-bell-icon { display: block; width: 28px; height: 28px; fill: #8f1019; }
    #studentNotificationsGlobal .notification-badge { position: absolute; top: -4px; right: -4px; display: grid; place-items: center; box-sizing: border-box; min-width: 24px; height: 24px; padding: 0 5px; border: 2px solid #fff; border-radius: 12px; background: #ef3939; color: #fff; font-size: .75rem; font-weight: 900; line-height: 1; }
    #studentNotificationsGlobal .notification-badge[hidden] { display: none !important; }
    #studentNotificationsGlobal .notification-panel { position: absolute; top: 68px; right: 0; box-sizing: border-box; width: min(450px, calc(100vw - 32px)); max-height: min(450px, calc(100vh - 110px)); overflow-y: auto; display: none; color: #241b1b; background: #fff; border: 2px solid #000; box-shadow: 0 8px 24px rgba(0,0,0,.22); }
    #studentNotificationsGlobal .notification-panel.is-open { display: block; }
    #studentNotificationsGlobal .notification-panel-header { display:flex; align-items:center; gap:8px; padding: 12px 14px; border-bottom:1px solid #ddd; }
    #studentNotificationsGlobal .notification-mark-all, #studentNotificationsGlobal .notification-clear-all, #studentNotificationsGlobal .notification-mark-read { border: 0; border-radius: 8px; padding: 8px 12px; background: #8f1019; color: #fff; font-weight: 700; cursor: pointer; }
    #studentNotificationsGlobal .notification-clear-all { display:inline-flex; align-items:center; gap:6px; }
    #studentNotificationsGlobal .notification-item { box-sizing: border-box; display: block; width: 100%; padding: 13px 15px; border: 0; border-bottom: 1px solid #e8dfdc; background: #fff; color: #111; text-align: left; }
    #studentNotificationsGlobal .notification-item.read { opacity: .66; }
    #studentNotificationsGlobal .notification-item.unread { position: relative; padding-left: 34px; background: #fff6f6; }
    #studentNotificationsGlobal .notification-item.unread::before { content: ''; position: absolute; left: 15px; top: 19px; width: 8px; height: 8px; border-radius: 50%; background: #8f1019; }
    #studentNotificationsGlobal .notification-item-content { display:block; }
    #studentNotificationsGlobal .notification-mark-read { margin-top:10px; padding:4px 8px; font-size:.8rem; }
    #studentNotificationsGlobal .notification-item strong, #studentNotificationsGlobal .notification-item span, #studentNotificationsGlobal .notification-item small { display: block; }
    #studentNotificationsGlobal .notification-item strong { color:#111; font-size: 1.05rem; font-weight:900; }
    #studentNotificationsGlobal .notification-item span { margin-top: 6px; color:#111; font-weight:700; line-height: 1.45; }
    #studentNotificationsGlobal .notification-item small { display:none; }
    #studentNotificationsGlobal .notification-empty { padding: 18px; text-align: center; font-weight: 700; }
</style>
<div class="student-notifications" id="studentNotificationsGlobal">
    <button type="button" class="notification-bell" id="notificationBellGlobal" aria-label="Notifications" aria-expanded="false" aria-controls="notificationPanelGlobal">
        <svg class="notification-bell-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 22a2.5 2.5 0 0 0 2.45-2h-4.9A2.5 2.5 0 0 0 12 22Zm7-6v-5a7 7 0 0 0-5.5-6.84V3a1.5 1.5 0 0 0-3 0v1.16A7 7 0 0 0 5 11v5l-2 2v1h18v-1l-2-2Z"/></svg>
        <span class="notification-badge" id="notificationBadgeGlobal" <?php echo $studentNotificationUnreadCount === 0 ? 'hidden' : ''; ?>><?php echo $studentNotificationUnreadCount > 99 ? '99+' : $studentNotificationUnreadCount; ?></span>
    </button>
    <div class="notification-panel" id="notificationPanelGlobal" role="region" aria-label="Notifications">
        <div class="notification-panel-header"><button type="button" class="notification-mark-all" id="markAllNotificationsReadGlobal">Mark All as Read</button><button type="button" class="notification-clear-all" id="clearAllNotificationsGlobal"><i class="fas fa-eraser" aria-hidden="true"></i> Clear Notifications</button></div>
        <div id="notificationListGlobal"><div class="notification-empty">Loading notifications...</div></div>
    </div>
</div>
<script>
(() => {
    const root = document.getElementById('studentNotificationsGlobal');
    const bell = document.getElementById('notificationBellGlobal');
    const panel = document.getElementById('notificationPanelGlobal');
    const list = document.getElementById('notificationListGlobal');
    const badge = document.getElementById('notificationBadgeGlobal');
    const csrf = <?php echo json_encode($_SESSION['csrf_token']); ?>;
    const setCount = count => {
        const safeCount = Math.max(0, Number(count) || 0);
        badge.hidden = safeCount === 0;
        badge.textContent = safeCount > 99 ? '99+' : String(safeCount);
        bell.setAttribute('aria-label', safeCount ? `Notifications, ${safeCount} unread` : 'Notifications');
    };
    const markAllAsRead = async () => {
        const body = new URLSearchParams({ csrf_token: csrf, action: 'mark_all_read' });
        const response = await fetch('notifications.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body });
        if (response.ok) await load();
    };
    const load = async () => {
        try {
            const response = await fetch('notifications.php', { credentials: 'same-origin' });
            if (!response.ok) throw new Error('Unable to load notifications');
            const data = await response.json();
            setCount(data.unread_count);
            list.replaceChildren();
            if (!data.notifications.length) {
                const empty = document.createElement('div'); empty.className = 'notification-empty'; empty.textContent = 'No notifications yet.'; list.appendChild(empty); return;
            }
            data.notifications.forEach(item => {
                const row = document.createElement('div'); row.className = 'notification-item ' + (Number(item.is_read) ? 'read' : 'unread');
                const content = document.createElement('div'); content.className = 'notification-item-content';
                const title = document.createElement('strong'); title.textContent = item.title;
                const message = document.createElement('span'); message.textContent = item.message;
                const date = document.createElement('small'); date.textContent = item.created_at;
                content.append(title, message, date); row.appendChild(content);
                if (!Number(item.is_read)) {
                    const markRead = document.createElement('button'); markRead.type = 'button'; markRead.className = 'notification-mark-read'; markRead.textContent = 'Mark as Read';
                    markRead.addEventListener('click', async () => {
                    const body = new URLSearchParams({ csrf_token: csrf, notification_id: item.notification_id });
                    const result = await fetch('notifications.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body });
                    if (result.ok) await load();
                    });
                    row.appendChild(markRead);
                }
                list.appendChild(row);
            });
        } catch (error) { list.textContent = 'Notifications are temporarily unavailable.'; }
    };
    bell.addEventListener('click', async () => {
        const isOpen = panel.classList.toggle('is-open'); bell.setAttribute('aria-expanded', String(isOpen));
        if (isOpen) await load();
        else await markAllAsRead();
    });
    document.addEventListener('click', event => {
        if (!event.target.closest('#studentNotificationsGlobal')) {
            const wasOpen = panel.classList.contains('is-open');
            panel.classList.remove('is-open');
            bell.setAttribute('aria-expanded', 'false');
            if (wasOpen) markAllAsRead();
        }
    });
    document.getElementById('markAllNotificationsReadGlobal').addEventListener('click', markAllAsRead);
    document.getElementById('clearAllNotificationsGlobal').addEventListener('click', async () => {
        const body = new URLSearchParams({ csrf_token: csrf, action: 'clear_all' });
        const response = await fetch('notifications.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body });
        if (response.ok) await load();
    });
    window.setInterval(load, 20000);
})();
</script>
