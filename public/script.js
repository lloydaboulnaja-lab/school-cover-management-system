function initApp() {
    // 1. Theme Management (System Default -> Light -> Dark)
    const themeToggleBtn = document.getElementById('themeToggle');
    const themeIcon = document.getElementById('themeIcon');
    const bellIcon = document.getElementById('bellIcon');
    const themeModeBadge = document.getElementById('themeModeBadge');
    const systemDarkQuery = window.matchMedia('(prefers-color-scheme: dark)');

    const THEME_CYCLE = ['system', 'light', 'dark'];
    const LIGHT_THEME_ICON_SRC = '../assets/sun.png';
    const DARK_THEME_ICON_SRC = '../assets/dark_sun.png';
    const LIGHT_BELL_ICON_SRC = '../assets/Bell-256.png';
    const DARK_BELL_ICON_SRC = '../assets/dark_bell.png';

    function getSavedThemeMode() {
        const stored = localStorage.getItem('hm_theme');
        return THEME_CYCLE.includes(stored) ? stored : 'system';
    }

    function applyTheme(mode) {
        const resolvedTheme =
            mode === 'system'
                ? (systemDarkQuery.matches ? 'dark' : 'light')
                : mode;

        document.documentElement.setAttribute('data-theme', resolvedTheme);

        if (themeIcon) {
            themeIcon.src = resolvedTheme === 'dark' ? DARK_THEME_ICON_SRC : LIGHT_THEME_ICON_SRC;
            themeIcon.alt = resolvedTheme === 'dark' ? 'Dark Mode' : 'Light Mode';
        }

        if (bellIcon) {
            bellIcon.src = resolvedTheme === 'dark' ? DARK_BELL_ICON_SRC : LIGHT_BELL_ICON_SRC;
        }

        if (themeModeBadge) {
            if (mode === 'system') {
                themeModeBadge.classList.remove('hidden');
            } else {
                themeModeBadge.classList.add('hidden');
            }
        }

        if (themeToggleBtn) {
            const labels = {
                system: `Theme: System Default (${resolvedTheme === 'dark' ? 'Dark' : 'Light'}) — Click for Light`,
                light: 'Theme: Light — Click for Dark',
                dark: 'Theme: Dark — Click for System Default'
            };
            themeToggleBtn.setAttribute('title', labels[mode]);
            themeToggleBtn.setAttribute('aria-label', labels[mode]);
        }
    }

    applyTheme(getSavedThemeMode());

    systemDarkQuery.addEventListener('change', () => {
        if (getSavedThemeMode() === 'system') {
            applyTheme('system');
        }
    });

    if (themeToggleBtn) {
        themeToggleBtn.addEventListener('click', () => {
            const currentMode = getSavedThemeMode();
            const nextIndex = (THEME_CYCLE.indexOf(currentMode) + 1) % THEME_CYCLE.length;
            const nextMode = THEME_CYCLE[nextIndex];
            localStorage.setItem('hm_theme', nextMode);
            applyTheme(nextMode);
        });
    }

    // 2. Responsive Sidebar Toggle (Desktop Rail Collapse + Mobile Slide-In Drawer)
    const toggleBtn = document.getElementById('sidebarToggle');
    const sidebar = document.getElementById('sidebar');
    const sidebarBackdrop = document.getElementById('sidebarBackdrop');
    const MOBILE_BREAKPOINT = 768;

    function isMobileViewport() {
        return window.innerWidth <= MOBILE_BREAKPOINT;
    }

    function openMobileDrawer() {
        if (!sidebar) return;
        sidebar.classList.add('mobile-open');
        if (sidebarBackdrop) sidebarBackdrop.classList.add('active');
        document.body.classList.add('drawer-open');
        if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'true');
    }

    function closeMobileDrawer() {
        if (!sidebar) return;
        sidebar.classList.remove('mobile-open');
        if (sidebarBackdrop) sidebarBackdrop.classList.remove('active');
        document.body.classList.remove('drawer-open');
        if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'false');
    }

    if (sidebar && !isMobileViewport() && localStorage.getItem('hm_sidebar_collapsed') === 'true') {
        sidebar.classList.add('collapsed');
    }

    if (toggleBtn && sidebar) {
        toggleBtn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();

            if (isMobileViewport()) {
                if (sidebar.classList.contains('mobile-open')) {
                    closeMobileDrawer();
                } else {
                    openMobileDrawer();
                }
            } else {
                sidebar.classList.toggle('collapsed');
                localStorage.setItem(
                    'hm_sidebar_collapsed',
                    sidebar.classList.contains('collapsed') ? 'true' : 'false'
                );
            }
        });
    }

    if (sidebarBackdrop) {
        sidebarBackdrop.addEventListener('click', closeMobileDrawer);
    }

    if (sidebar) {
        sidebar.querySelectorAll('.nav-link').forEach((link) => {
            link.addEventListener('click', () => {
                if (isMobileViewport()) {
                    closeMobileDrawer();
                }
            });
        });
    }

    window.addEventListener('resize', () => {
        if (!isMobileViewport() && sidebar && sidebar.classList.contains('mobile-open')) {
            closeMobileDrawer();
        }
    });

    // 3. Log Staff Absence Modal (+ New Issue — Cover Supervisor Only)
    const absenceModal = document.getElementById('absenceModal');
    const openAbsenceBtns = document.querySelectorAll('[data-open-absence-modal]');
    const closeAbsenceBtn = document.getElementById('closeAbsenceModal');
    const cancelAbsenceBtn = document.getElementById('cancelAbsenceModal');

    function openAbsenceModal() {
        if (!absenceModal) return;
        absenceModal.classList.add('open');
        absenceModal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('modal-open');
    }

    function closeAbsenceModal() {
        if (!absenceModal) return;
        absenceModal.classList.remove('open');
        absenceModal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('modal-open');
    }

    openAbsenceBtns.forEach((btn) => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            openAbsenceModal();
        });
    });

    if (closeAbsenceBtn) {
        closeAbsenceBtn.addEventListener('click', closeAbsenceModal);
    }

    if (cancelAbsenceBtn) {
        cancelAbsenceBtn.addEventListener('click', closeAbsenceModal);
    }

    if (absenceModal) {
        absenceModal.addEventListener('click', (e) => {
            if (e.target === absenceModal) {
                closeAbsenceModal();
            }
        });
    }

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            if (absenceModal && absenceModal.classList.contains('open')) {
                closeAbsenceModal();
            }
            if (sidebar && sidebar.classList.contains('mobile-open')) {
                closeMobileDrawer();
            }
        }
    });

    // 4. Unified Live Search Filter (Dashboard & Allocate Tables)
    const searchInputs = document.querySelectorAll('[data-filter-target]');

    searchInputs.forEach((input) => {
        const targetSelector = input.getAttribute('data-filter-target');
        const targetTable = document.querySelector(targetSelector);

        if (!targetTable) {
            return;
        }

        input.addEventListener('input', () => {
            const query = input.value.trim().toLowerCase();
            const rows = targetTable.querySelectorAll('tbody tr');

            rows.forEach((row) => {
                const text = row.textContent.toLowerCase();
                row.style.display = text.includes(query) ? '' : 'none';
            });
        });
    });

    // 5. Clickable Uncovered Lesson Rows (Allocate Workspace)
    const lessonRows = document.querySelectorAll('.lesson-row[data-href]');

    lessonRows.forEach((row) => {
        row.addEventListener('click', () => {
            const destination = row.getAttribute('data-href');
            if (destination) {
                window.location.href = destination;
            }
        });
    });

    // 6. Interactive Notification Bell Dropdown & Mark All as Read
    const notificationWrapper = document.getElementById('notificationWrapper');
    const notificationBtn = document.getElementById('notificationBtn');
    const notificationDropdown = document.getElementById('notificationDropdown');
    const markAllReadBtn = document.getElementById('markAllReadBtn');
    const notificationBadge = document.getElementById('notificationBadge');

    if (notificationBtn && notificationDropdown) {
        notificationBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            if (isMobileViewport()) {
                closeMobileDrawer();
            }
            const isOpen = notificationDropdown.classList.toggle('open');
            notificationBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        });

        document.addEventListener('click', (e) => {
            if (notificationWrapper && !notificationWrapper.contains(e.target)) {
                notificationDropdown.classList.remove('open');
                notificationBtn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    if (markAllReadBtn) {
        markAllReadBtn.addEventListener('click', async (e) => {
            e.stopPropagation();

            try {
                const response = await fetch('mark_notifications.php', {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                });

                const data = await response.json();

                if (data.success) {
                    if (notificationBadge) {
                        notificationBadge.textContent = '0';
                        notificationBadge.classList.add('hidden');
                    }

                    const unreadItems = document.querySelectorAll('.notification-item.unread');
                    unreadItems.forEach((item) => {
                        item.classList.remove('unread');
                        item.classList.add('read');
                    });

                    markAllReadBtn.classList.add('hidden');
                }
            } catch (err) {
                // Keep UI intact if request fails
            }
        });
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initApp);
} else {
    initApp();
}