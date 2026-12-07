-- =========================================================================
-- Hivemind ED - Sanitized Demo Database Seed (Safe for GitHub)
-- All accounts use password: password123
-- =========================================================================

CREATE DATABASE IF NOT EXISTS cover_system CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE cover_system;

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS Notification;
DROP TABLE IF EXISTS Allocation;
DROP TABLE IF EXISTS Absences;
DROP TABLE IF EXISTS Timetable;
DROP TABLE IF EXISTS Staff;

SET FOREIGN_KEY_CHECKS = 1;

-- 1. Staff Table
CREATE TABLE Staff (
    staff_id INT AUTO_INCREMENT PRIMARY KEY,
    first_Name VARCHAR(50) NOT NULL,
    last_name VARCHAR(50) NOT NULL,
    email VARCHAR(100) NOT NULL UNIQUE,
    subject VARCHAR(50) NOT NULL,
    role VARCHAR(50) NOT NULL DEFAULT 'Teacher',
    password VARCHAR(255) NOT NULL,
    hours INT NOT NULL DEFAULT 20,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    reset_token VARCHAR(64) NULL DEFAULT NULL,
    reset_expires DATETIME NULL DEFAULT NULL,
    calendar_token VARCHAR(64) NULL DEFAULT NULL UNIQUE
);

-- 2. Timetable Table
CREATE TABLE Timetable (
    timetable_id INT AUTO_INCREMENT PRIMARY KEY,
    staff_id INT NOT NULL,
    day_of_week VARCHAR(20) NOT NULL,
    period INT NOT NULL,
    Room VARCHAR(50) NOT NULL,
    subject VARCHAR(50) NOT NULL,
    year_group VARCHAR(20) NULL DEFAULT 'Y9',
    class_code VARCHAR(50) NULL DEFAULT NULL,
    FOREIGN KEY (staff_id) REFERENCES Staff(staff_id) ON DELETE CASCADE
);

-- 3. Absences Table
CREATE TABLE Absences (
    absence_id INT AUTO_INCREMENT PRIMARY KEY,
    staff_id INT NOT NULL,
    date DATE NOT NULL,
    reason VARCHAR(100) NOT NULL DEFAULT 'Illness',
    FOREIGN KEY (staff_id) REFERENCES Staff(staff_id) ON DELETE CASCADE
);

-- 4. Allocation Table
CREATE TABLE Allocation (
    allocation_id INT AUTO_INCREMENT PRIMARY KEY,
    timetable_id INT NOT NULL,
    staff_id INT NOT NULL,
    date DATE NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Assigned',
    acknowledged_at DATETIME NULL DEFAULT NULL,
    completed_at DATETIME NULL DEFAULT NULL,
    FOREIGN KEY (timetable_id) REFERENCES Timetable(timetable_id) ON DELETE CASCADE,
    FOREIGN KEY (staff_id) REFERENCES Staff(staff_id) ON DELETE CASCADE
);

-- 5. Notification Table
CREATE TABLE Notification (
    notification_id INT AUTO_INCREMENT PRIMARY KEY,
    staff_id INT NOT NULL,
    message TEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (staff_id) REFERENCES Staff(staff_id) ON DELETE CASCADE
);

-- =========================================================================
-- SEED STAFF (12 Fictional Accounts - Password: password123)
-- =========================================================================
INSERT INTO Staff (staff_id, first_Name, last_name, email, subject, role, password, hours, is_active, calendar_token) VALUES
(1, 'Alex', 'Morgan', 'admin@hivemind.ed', 'Administration', 'Cover Supervisor', '$2y$10$HivemindEdDemoSalt123u5OLAu5KT436vucXEYtAhNKgDJIk9Z3m', 20, 1, 'demo_token_admin_01a9f8e7d6c5b4a3'),
(2, 'Sarah', 'Jenkins', 'slt@hivemind.ed', 'Leadership', 'SLT Member', '$2y$10$HivemindEdDemoSalt123u5OLAu5KT436vucXEYtAhNKgDJIk9Z3m', 20, 1, 'demo_token_slt_02b8e7d6c5b4a3f2'),
(3, 'Daniel', 'Carter', 'd.carter@hivemind.ed', 'Mathematics', 'Teacher', '$2y$10$HivemindEdDemoSalt123u5OLAu5KT436vucXEYtAhNKgDJIk9Z3m', 20, 1, 'demo_token_dcarter_03c7d6c5b4a3f2e1'),
(4, 'Priya', 'Patel', 'p.patel@hivemind.ed', 'Mathematics', 'Teacher', '$2y$10$HivemindEdDemoSalt123u5OLAu5KT436vucXEYtAhNKgDJIk9Z3m', 19, 1, 'demo_token_ppatel_04d6c5b4a3f2e1d0'),
(5, 'Liam', 'O''Connor', 'l.oconnor@hivemind.ed', 'Mathematics', 'Teacher', '$2y$10$HivemindEdDemoSalt123u5OLAu5KT436vucXEYtAhNKgDJIk9Z3m', 20, 1, 'demo_token_loconnor_05e5b4a3f2e1d0c9'),
(6, 'Hannah', 'Brooks', 'h.brooks@hivemind.ed', 'Science', 'Teacher', '$2y$10$HivemindEdDemoSalt123u5OLAu5KT436vucXEYtAhNKgDJIk9Z3m', 20, 1, 'demo_token_hbrooks_06f4a3f2e1d0c9b8'),
(7, 'Marcus', 'Reed', 'm.reed@hivemind.ed', 'Science', 'Teacher', '$2y$10$HivemindEdDemoSalt123u5OLAu5KT436vucXEYtAhNKgDJIk9Z3m', 20, 1, 'demo_token_mreed_07a3f2e1d0c9b8a7'),
(8, 'Chloe', 'Bennett', 'c.bennett@hivemind.ed', 'Computer Science', 'Teacher', '$2y$10$HivemindEdDemoSalt123u5OLAu5KT436vucXEYtAhNKgDJIk9Z3m', 20, 1, 'demo_token_cbennett_08b2e1d0c9b8a7f6'),
(9, 'David', 'Hughes', 'd.hughes@hivemind.ed', 'English', 'Teacher', '$2y$10$HivemindEdDemoSalt123u5OLAu5KT436vucXEYtAhNKgDJIk9Z3m', 20, 1, 'demo_token_dhughes_09c1d0c9b8a7f6e5'),
(10, 'Amira', 'Khan', 'a.khan@hivemind.ed', 'History', 'Teacher', '$2y$10$HivemindEdDemoSalt123u5OLAu5KT436vucXEYtAhNKgDJIk9Z3m', 20, 1, 'demo_token_akhan_10d0c9b8a7f6e5d4'),
(11, 'Tom', 'Fletcher', 't.fletcher@hivemind.ed', 'Geography', 'Teacher', '$2y$10$HivemindEdDemoSalt123u5OLAu5KT436vucXEYtAhNKgDJIk9Z3m', 20, 1, 'demo_token_tfletcher_11e9b8a7f6e5d4c3'),
(12, 'Elena', 'Novak', 'e.novak@hivemind.ed', 'Art & Design', 'Teacher', '$2y$10$HivemindEdDemoSalt123u5OLAu5KT436vucXEYtAhNKgDJIk9Z3m', 20, 1, 'demo_token_enovak_12f8a7f6e5d4c3b2');

-- =========================================================================
-- SEED WEEKLY TIMETABLE (147 Fictional Lessons across Monday - Friday)
-- =========================================================================
INSERT INTO Timetable (staff_id, day_of_week, period, Room, subject, year_group, class_code) VALUES
-- Daniel Carter (Mathematics)
(3, 'Monday', 1, 'M101', 'Mathematics', 'Y8', '08A/Ma1'),
(3, 'Monday', 2, 'M101', 'Mathematics', 'Y10', '10B/Ma1'),
(3, 'Monday', 4, 'M101', 'Mathematics', 'Y11', '11A/Ma2'),
(3, 'Tuesday', 1, 'M101', 'Mathematics', 'Y8', '08A/Ma1'),
(3, 'Tuesday', 2, 'M101', 'Mathematics', 'Y10', '10B/Ma1'),
(3, 'Tuesday', 4, 'M101', 'Mathematics', 'Y11', '11A/Ma2'),
(3, 'Wednesday', 1, 'M101', 'Mathematics', 'Y8', '08A/Ma1'),
(3, 'Wednesday', 2, 'M101', 'Mathematics', 'Y10', '10B/Ma1'),
(3, 'Wednesday', 4, 'M101', 'Mathematics', 'Y11', '11A/Ma2'),
(3, 'Thursday', 1, 'M101', 'Mathematics', 'Y8', '08A/Ma1'),
(3, 'Thursday', 2, 'M101', 'Mathematics', 'Y10', '10B/Ma1'),
(3, 'Thursday', 4, 'M101', 'Mathematics', 'Y11', '11A/Ma2'),
(3, 'Friday', 1, 'M101', 'Mathematics', 'Y8', '08A/Ma1'),
(3, 'Friday', 2, 'M101', 'Mathematics', 'Y10', '10B/Ma1'),
(3, 'Friday', 4, 'M101', 'Mathematics', 'Y11', '11A/Ma2'),

-- Priya Patel (Mathematics)
(4, 'Monday', 3, 'M102', 'Mathematics', 'Y9', '09A/Ma1'),
(4, 'Monday', 5, 'M102', 'Mathematics', 'Y7', '07B/Ma1'),
(4, 'Tuesday', 3, 'M102', 'Mathematics', 'Y9', '09A/Ma1'),
(4, 'Tuesday', 5, 'M102', 'Mathematics', 'Y7', '07B/Ma1'),
(4, 'Tuesday', 6, 'M102', 'Mathematics', 'Y10', '10C/Ma2'),
(4, 'Wednesday', 3, 'M102', 'Mathematics', 'Y9', '09A/Ma1'),
(4, 'Wednesday', 5, 'M102', 'Mathematics', 'Y7', '07B/Ma1'),
(4, 'Thursday', 3, 'M102', 'Mathematics', 'Y9', '09A/Ma1'),
(4, 'Thursday', 5, 'M102', 'Mathematics', 'Y7', '07B/Ma1'),
(4, 'Thursday', 6, 'M102', 'Mathematics', 'Y11', '11B/Ma1'),
(4, 'Friday', 3, 'M102', 'Mathematics', 'Y9', '09A/Ma1'),
(4, 'Friday', 5, 'M102', 'Mathematics', 'Y7', '07B/Ma1'),

-- Liam O'Connor (Mathematics)
(5, 'Monday', 1, 'M103', 'Mathematics', 'Y8', '08A/Ma2'),
(5, 'Monday', 3, 'M103', 'Mathematics', 'Y11', '11A/Ma1'),
(5, 'Monday', 6, 'M103', 'Mathematics', 'Y9', '09C/Ma2'),
(5, 'Tuesday', 1, 'M103', 'Mathematics', 'Y8', '08A/Ma2'),
(5, 'Tuesday', 3, 'M103', 'Mathematics', 'Y11', '11A/Ma1'),
(5, 'Tuesday', 6, 'M103', 'Mathematics', 'Y9', '09C/Ma2'),
(5, 'Wednesday', 1, 'M103', 'Mathematics', 'Y8', '08A/Ma2'),
(5, 'Wednesday', 3, 'M103', 'Mathematics', 'Y11', '11A/Ma1'),
(5, 'Wednesday', 6, 'M103', 'Mathematics', 'Y9', '09C/Ma2'),
(5, 'Thursday', 1, 'M103', 'Mathematics', 'Y8', '08A/Ma2'),
(5, 'Thursday', 3, 'M103', 'Mathematics', 'Y11', '11A/Ma1'),
(5, 'Thursday', 6, 'M103', 'Mathematics', 'Y9', '09C/Ma2'),
(5, 'Friday', 1, 'M103', 'Mathematics', 'Y8', '08A/Ma2'),
(5, 'Friday', 3, 'M103', 'Mathematics', 'Y11', '11A/Ma1'),
(5, 'Friday', 6, 'M103', 'Mathematics', 'Y9', '09C/Ma2'),

-- Hannah Brooks (Science)
(6, 'Monday', 2, 'S201', 'Science', 'Y9', '09A/Sc1'),
(6, 'Monday', 3, 'S201', 'Science', 'Y10', '10A/Sc1'),
(6, 'Monday', 5, 'S201', 'Science', 'Y8', '08B/Sc1'),
(6, 'Tuesday', 2, 'S201', 'Science', 'Y9', '09A/Sc1'),
(6, 'Tuesday', 3, 'S201', 'Science', 'Y10', '10A/Sc1'),
(6, 'Tuesday', 5, 'S201', 'Science', 'Y8', '08B/Sc1'),
(6, 'Wednesday', 2, 'S201', 'Science', 'Y9', '09A/Sc1'),
(6, 'Wednesday', 3, 'S201', 'Science', 'Y10', '10A/Sc1'),
(6, 'Wednesday', 5, 'S201', 'Science', 'Y8', '08B/Sc1'),
(6, 'Thursday', 2, 'S201', 'Science', 'Y9', '09A/Sc1'),
(6, 'Thursday', 3, 'S201', 'Science', 'Y10', '10A/Sc1'),
(6, 'Thursday', 5, 'S201', 'Science', 'Y8', '08B/Sc1'),
(6, 'Friday', 2, 'S201', 'Science', 'Y9', '09A/Sc1'),
(6, 'Friday', 3, 'S201', 'Science', 'Y10', '10A/Sc1'),
(6, 'Friday', 5, 'S201', 'Science', 'Y8', '08B/Sc1'),

-- Marcus Reed (Science)
(7, 'Monday', 1, 'S202', 'Science', 'Y7', '07A/Sc1'),
(7, 'Monday', 4, 'S202', 'Science', 'Y11', '11A/Sc1'),
(7, 'Monday', 6, 'S202', 'Science', 'Y10', '10B/Sc2'),
(7, 'Tuesday', 1, 'S202', 'Science', 'Y7', '07A/Sc1'),
(7, 'Tuesday', 4, 'S202', 'Science', 'Y11', '11A/Sc1'),
(7, 'Tuesday', 6, 'S202', 'Science', 'Y10', '10B/Sc2'),
(7, 'Wednesday', 1, 'S202', 'Science', 'Y7', '07A/Sc1'),
(7, 'Wednesday', 4, 'S202', 'Science', 'Y11', '11A/Sc1'),
(7, 'Wednesday', 6, 'S202', 'Science', 'Y10', '10B/Sc2'),
(7, 'Thursday', 1, 'S202', 'Science', 'Y7', '07A/Sc1'),
(7, 'Thursday', 4, 'S202', 'Science', 'Y11', '11A/Sc1'),
(7, 'Thursday', 6, 'S202', 'Science', 'Y10', '10B/Sc2'),
(7, 'Friday', 1, 'S202', 'Science', 'Y7', '07A/Sc1'),
(7, 'Friday', 4, 'S202', 'Science', 'Y11', '11A/Sc1'),
(7, 'Friday', 6, 'S202', 'Science', 'Y10', '10B/Sc2'),

-- Chloe Bennett (Computer Science)
(8, 'Monday', 1, 'IT01', 'Computer Science', 'Y10', '10A/Cs1'),
(8, 'Monday', 2, 'IT01', 'Computer Science', 'Y11', '11A/Cs1'),
(8, 'Monday', 4, 'IT01', 'Computer Science', 'Y8', '08C/Cs1'),
(8, 'Tuesday', 1, 'IT01', 'Computer Science', 'Y10', '10A/Cs1'),
(8, 'Tuesday', 2, 'IT01', 'Computer Science', 'Y11', '11A/Cs1'),
(8, 'Tuesday', 4, 'IT01', 'Computer Science', 'Y8', '08C/Cs1'),
(8, 'Wednesday', 1, 'IT01', 'Computer Science', 'Y10', '10A/Cs1'),
(8, 'Wednesday', 2, 'IT01', 'Computer Science', 'Y11', '11A/Cs1'),
(8, 'Wednesday', 4, 'IT01', 'Computer Science', 'Y8', '08C/Cs1'),
(8, 'Thursday', 1, 'IT01', 'Computer Science', 'Y10', '10A/Cs1'),
(8, 'Thursday', 2, 'IT01', 'Computer Science', 'Y11', '11A/Cs1'),
(8, 'Thursday', 4, 'IT01', 'Computer Science', 'Y8', '08C/Cs1'),
(8, 'Friday', 1, 'IT01', 'Computer Science', 'Y10', '10A/Cs1'),
(8, 'Friday', 2, 'IT01', 'Computer Science', 'Y11', '11A/Cs1'),
(8, 'Friday', 4, 'IT01', 'Computer Science', 'Y8', '08C/Cs1'),

-- David Hughes (English)
(9, 'Monday', 1, 'E104', 'English', 'Y9', '09B/En1'),
(9, 'Monday', 3, 'E104', 'English', 'Y11', '11B/En1'),
(9, 'Monday', 5, 'E104', 'English', 'Y7', '07A/En1'),
(9, 'Tuesday', 1, 'E104', 'English', 'Y9', '09B/En1'),
(9, 'Tuesday', 3, 'E104', 'English', 'Y11', '11B/En1'),
(9, 'Tuesday', 5, 'E104', 'English', 'Y7', '07A/En1'),
(9, 'Wednesday', 1, 'E104', 'English', 'Y9', '09B/En1'),
(9, 'Wednesday', 3, 'E104', 'English', 'Y11', '11B/En1'),
(9, 'Wednesday', 5, 'E104', 'English', 'Y7', '07A/En1'),
(9, 'Thursday', 1, 'E104', 'English', 'Y9', '09B/En1'),
(9, 'Thursday', 3, 'E104', 'English', 'Y11', '11B/En1'),
(9, 'Thursday', 5, 'E104', 'English', 'Y7', '07A/En1'),
(9, 'Friday', 1, 'E104', 'English', 'Y9', '09B/En1'),
(9, 'Friday', 3, 'E104', 'English', 'Y11', '11B/En1'),
(9, 'Friday', 5, 'E104', 'English', 'Y7', '07A/En1'),

-- Amira Khan (History)
(10, 'Monday', 2, 'H102', 'History', 'Y8', '08B/Hi1'),
(10, 'Monday', 4, 'H102', 'History', 'Y10', '10A/Hi1'),
(10, 'Monday', 6, 'H102', 'History', 'Y9', '09C/Hi1'),
(10, 'Tuesday', 2, 'H102', 'History', 'Y8', '08B/Hi1'),
(10, 'Tuesday', 4, 'H102', 'History', 'Y10', '10A/Hi1'),
(10, 'Tuesday', 6, 'H102', 'History', 'Y9', '09C/Hi1'),
(10, 'Wednesday', 2, 'H102', 'History', 'Y8', '08B/Hi1'),
(10, 'Wednesday', 4, 'H102', 'History', 'Y10', '10A/Hi1'),
(10, 'Wednesday', 6, 'H102', 'History', 'Y9', '09C/Hi1'),
(10, 'Thursday', 2, 'H102', 'History', 'Y8', '08B/Hi1'),
(10, 'Thursday', 4, 'H102', 'History', 'Y10', '10A/Hi1'),
(10, 'Thursday', 6, 'H102', 'History', 'Y9', '09C/Hi1'),
(10, 'Friday', 2, 'H102', 'History', 'Y8', '08B/Hi1'),
(10, 'Friday', 4, 'H102', 'History', 'Y10', '10A/Hi1'),
(10, 'Friday', 6, 'H102', 'History', 'Y9', '09C/Hi1'),

-- Tom Fletcher (Geography)
(11, 'Monday', 1, 'G105', 'Geography', 'Y7', '07C/Gg1'),
(11, 'Monday', 3, 'G105', 'Geography', 'Y10', '10B/Gg1'),
(11, 'Monday', 5, 'G105', 'Geography', 'Y11', '11A/Gg1'),
(11, 'Tuesday', 1, 'G105', 'Geography', 'Y7', '07C/Gg1'),
(11, 'Tuesday', 3, 'G105', 'Geography', 'Y10', '10B/Gg1'),
(11, 'Tuesday', 5, 'G105', 'Geography', 'Y11', '11A/Gg1'),
(11, 'Wednesday', 1, 'G105', 'Geography', 'Y7', '07C/Gg1'),
(11, 'Wednesday', 3, 'G105', 'Geography', 'Y10', '10B/Gg1'),
(11, 'Wednesday', 5, 'G105', 'Geography', 'Y11', '11A/Gg1'),
(11, 'Thursday', 1, 'G105', 'Geography', 'Y7', '07C/Gg1'),
(11, 'Thursday', 3, 'G105', 'Geography', 'Y10', '10B/Gg1'),
(11, 'Thursday', 5, 'G105', 'Geography', 'Y11', '11A/Gg1'),
(11, 'Friday', 1, 'G105', 'Geography', 'Y7', '07C/Gg1'),
(11, 'Friday', 3, 'G105', 'Geography', 'Y10', '10B/Gg1'),
(11, 'Friday', 5, 'G105', 'Geography', 'Y11', '11A/Gg1'),

-- Elena Novak (Art & Design)
(12, 'Monday', 2, 'A003', 'Art & Design', 'Y7', '07B/Ar1'),
(12, 'Monday', 4, 'A003', 'Art & Design', 'Y9', '09A/Ar1'),
(12, 'Monday', 6, 'A003', 'Art & Design', 'Y10', '10A/Ar1'),
(12, 'Tuesday', 2, 'A003', 'Art & Design', 'Y7', '07B/Ar1'),
(12, 'Tuesday', 4, 'A003', 'Art & Design', 'Y9', '09A/Ar1'),
(12, 'Tuesday', 6, 'A003', 'Art & Design', 'Y10', '10A/Ar1'),
(12, 'Wednesday', 2, 'A003', 'Art & Design', 'Y7', '07B/Ar1'),
(12, 'Wednesday', 4, 'A003', 'Art & Design', 'Y9', '09A/Ar1'),
(12, 'Wednesday', 6, 'A003', 'Art & Design', 'Y10', '10A/Ar1'),
(12, 'Thursday', 2, 'A003', 'Art & Design', 'Y7', '07B/Ar1'),
(12, 'Thursday', 4, 'A003', 'Art & Design', 'Y9', '09A/Ar1'),
(12, 'Thursday', 6, 'A003', 'Art & Design', 'Y10', '10A/Ar1'),
(12, 'Friday', 2, 'A003', 'Art & Design', 'Y7', '07B/Ar1'),
(12, 'Friday', 4, 'A003', 'Art & Design', 'Y9', '09A/Ar1'),
(12, 'Friday', 6, 'A003', 'Art & Design', 'Y10', '10A/Ar1');

-- =========================================================================
-- SEED TODAY'S ABSENCES (2 Absent Teachers: Daniel Carter & Hannah Brooks)
-- =========================================================================
INSERT INTO Absences (staff_id, date, reason) VALUES
(3, CURRENT_DATE, 'Illness'),
(6, CURRENT_DATE, 'Training / CPD');

-- =========================================================================
-- SEED SAMPLE COVER ALLOCATION (Priya Patel covering Daniel Carter's P1 today)
-- =========================================================================
INSERT INTO Allocation (timetable_id, staff_id, date, status)
SELECT timetable_id, 4, CURRENT_DATE, 'Assigned'
FROM Timetable
WHERE staff_id = 3
  AND period = 1
  AND day_of_week = IF(DAYNAME(CURRENT_DATE) IN ('Monday','Tuesday','Wednesday','Thursday','Friday'), DAYNAME(CURRENT_DATE), 'Monday')
LIMIT 1;

-- =========================================================================
-- SEED SAMPLE NOTIFICATIONS
-- =========================================================================
INSERT INTO Notification (staff_id, message, is_read) VALUES
(1, '2 staff absences logged for today (Daniel Carter, Hannah Brooks).', 0),
(4, 'Cover Assigned: P1 Mathematics (Y8) in M101 today. Please acknowledge on your Home dashboard.', 0),
(4, 'New personal timetable access link generated — copy it from your Home dashboard for quick mobile access.', 0);