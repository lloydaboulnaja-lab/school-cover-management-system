# Hivemind ED — School Cover Management System

A role-based web application built with PHP, MySQL, HTML/CSS, and JavaScript to streamline daily staff absence logging, clash-free cover allocation, and teacher cover acknowledgements.

---

## Key Features

### Cover Supervisor Workflow
* **Live Cover Dashboard (`public/index.php`):** Displays daily stats for absent staff, uncovered lessons, covered lessons, and available teachers filtered to the active weekday.
* **Absence Logging (`+ New Issue`):** Modal workflow to record staff absences with duplicate-date validation and automatic queuing of that teacher's scheduled periods.
* **Smart Cover Allocation (`public/allocate.php`):** Detects timetable clashes (`P1`–`P6`) in real time, ranks free teachers by subject match and remaining cover hours, decrements cover quotas upon allocation, and sends instant notifications.

### Teacher Portal & Personal Timetable Link
* **Role-Tailored Home View (`public/index.php`):** Displays today's assigned cover alongside the teacher's own scheduled classes and remaining cover hours.
* **Two-Stage Cover Acknowledgement:** Teachers click **Acknowledge** upon viewing a cover assignment and **Mark Completed** after the lesson finishes—notifying the Cover Supervisor at each step.
* **Cover History (`public/history.php`):** Full searchable log of past and active cover lessons assigned to the logged-in teacher.
* **Personal Access Link (`public/personal_timetable.php`):** Generates a unique, read-only token URL (`?token=...`) so teachers can bookmark their Monday–Friday schedule on mobile without logging in, with one-click copy and token regeneration.

### School Timetable & System Controls
* **Full School Timetable (`public/timetable.php`):** Interactive Monday–Friday schedule with **Period (`P1`–`P6`)** and **Department** dropdowns, live search filtering, and 15-row **Show More** pagination.
* **Notifications & Theme Modes:** Live unread notification bell dropdown (`public/mark_notifications.php`) and a three-state theme switcher (**Light**, **Dark**, and **System Default**).
* **Authentication & Password Recovery:** Secure login, role-aware registration, and token-based password reset (`login.php`, `register.php`, `forgot_password.php`, `reset_password.php`).

---

## Tech Stack

* **Backend:** PHP 8+ (PDO with prepared statements)
* **Database:** MySQL / MariaDB
* **Frontend:** Semantic HTML5, Custom CSS3 (CSS Variables), Vanilla JavaScript
* **Local Server Environment:** XAMPP (Apache + MySQL + phpMyAdmin)

---

## Project Structure

```text
hivemind-ed/
├── assets/                     # Logos, navigation icons, and UI graphics
├── config/
│   └── db.php                  # PDO database connection configuration
└── public/
    ├── index.php               # Main dashboard (Cover Supervisor, SLT & Teacher views)
    ├── allocate.php            # Cover assignment & timetable clash checker
    ├── timetable.php           # Weekly school timetable with filters & pagination
    ├── history.php             # Teacher cover allocation history
    ├── personal_timetable.php  # Token-based read-only personal timetable
    ├── login.php               # User authentication
    ├── register.php            # Account creation with role selection
    ├── forgot_password.php     # Password reset token request
    ├── reset_password.php      # Password update form
    ├── logout.php              # Session termination
    ├── mark_notifications.php  # AJAX endpoint to mark notifications read
    ├── style.css               # Global styling, responsive layout & themes
    ├── script.js               # Sidebar toggle, theme switcher, live search & modals
    └── reset_db.sql            # Sanitized demo schema & seed data
```

---

## Local Setup (XAMPP)

1. **Clone the repository** into your XAMPP `htdocs` directory:
   ```bash
   git clone [https://github.com/](https://github.com/)<your-username>/<your-repo-name>.git
   ```
2. **Start Apache and MySQL** from the XAMPP Control Panel.
3. **Create the database:**
   * Open `http://localhost/phpmyadmin`.
   * Create a new database named `cover_system`.
   * Select `cover_system`, open the **Import** tab, and run `public/reset_db.sql`.
4. **Verify database credentials** in `config/db.php`:
   ```php
   $host = 'localhost';
   $dbname = 'cover_system';
   $username = 'root';
   $password = '';
   ```
5. **Launch the app** in your browser:
   ```text
   http://localhost/<your-repo-name>/public/login.php
   ```

---

## Demo Accounts

All seeded accounts in `public/reset_db.sql` use the password **`password123`**:

| Role | Name | Email | Purpose |
| :--- | :--- | :--- | :--- |
| **Cover Supervisor** | Alex Morgan | `admin@hivemind.ed` | Full dashboard, log absences, allocate cover |
| **SLT Member** | Sarah Jenkins | `slt@hivemind.ed` | Read-only leadership dashboard view |
| **Teacher** | Priya Patel | `p.patel@hivemind.ed` | Pre-assigned P1 cover today to test Acknowledge / Complete |
| **Teacher** | Liam O'Connor | `l.oconnor@hivemind.ed` | Scheduled in P1 daily to test clash detection |
| **Teacher (Absent)** | Daniel Carter | `d.carter@hivemind.ed` | Pre-seeded absent today |
| **Teacher (Absent)** | Hannah Brooks | `h.brooks@hivemind.ed` | Pre-seeded absent today |