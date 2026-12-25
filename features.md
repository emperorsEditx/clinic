# Clinic Management System: Features

This file lists what the **Laravel web application** does today, based on its routes, controllers, services,
policies, database tables and screens. The Desktop Application (NativePHP build and portable launcher) is not covered.

**Stack:** Laravel 13, PHP 8.3, MySQL 8, Blade, Tailwind CSS 4, Alpine.js, Vite.

## Contents

1. [Users, roles and login](#1-users-roles-and-login)
2. [Dashboard](#2-dashboard)
3. [Patients](#3-patients)
4. [Medical history](#4-medical-history)
5. [Appointments](#5-appointments)
6. [Visits and waiting room](#6-visits-and-waiting-room)
7. [Consultations](#7-consultations)
8. [Prescriptions](#8-prescriptions)
9. [Medications](#9-medications)
10. [Follow-ups](#10-follow-ups)
11. [Laboratory](#11-laboratory)
12. [Reports and exports](#12-reports-and-exports)
13. [Notifications](#13-notifications)
14. [Clinic settings](#14-clinic-settings)
15. [Audit log and security](#15-audit-log-and-security)
16. [Automatic jobs and backups](#16-automatic-jobs-and-backups)
17. [Not included yet](#17-not-included-yet)

## How a patient moves through the system

1. Reception registers the patient and books an appointment, or records a walk-in visit.
2. Check-in opens a visit and puts the patient in the doctor's waiting room.
3. The doctor records the consultation, writes the prescription and requests lab tests on one screen.
4. The lab uploads the report, and the doctor is notified and reviews it.
5. Completing the consultation locks the record, finalises the prescription, starts the medication courses and
   schedules the follow-up.

## 1. Users, roles and login

- Email and password login with "remember me". Attempts are limited to 5 per minute per email and IP address.
- Four roles: Administrator, Doctor, Receptionist and Lab Technician. One user can hold several roles.
- Administrators can add, edit, search, activate and deactivate users, and reset their passwords.
- Deactivated users are signed out on their next request. Users are never deleted, so old records keep their author.
- Doctor details (qualifications, specialisation, registration number) are stored and printed on prescriptions.
- Every user can edit their own name, email and phone, and change their own password.
- Passwords need at least 8 characters, with letters and numbers.

| What they can do | Admin | Doctor | Receptionist | Lab technician |
|---|:-:|:-:|:-:|:-:|
| View patient details | Yes | Yes | Yes | Name search only |
| Register and edit patients | Yes | | Yes | |
| Archive and restore patients | Yes | | | |
| View clinical records | Yes | Yes | | |
| Write medical history, consultations and prescriptions | | Yes | | |
| Authorise repeat prescriptions, manage medication courses | | Yes | | |
| View appointments | Yes | Yes | Yes | |
| Book and change appointments | Yes | | Yes | |
| Record visits and check in patients | Yes | Yes | Yes | |
| View lab requests and reports | Yes | Yes | | Yes |
| Request lab tests and review reports | | Yes | | |
| Update lab status and upload reports | | | | Yes |
| Manage lab test catalogue | Yes | | | Yes |
| Manage medicine catalogue | Yes | Yes | | |
| Reports, users, settings, audit log | Yes | | | |

## 2. Dashboard

- Cards for total patients, new registrations, appointments, pending appointments, completed visits, pending lab
  work and follow-ups due.
- Lists for appointments, waiting room, recent consultations, recent visits, upcoming follow-ups, recent
  registrations and recent lab reports.
- Date range filter, with today as the default.
- Each user sees only what their role allows. Doctors who are not also administrators see their own appointments,
  visits, consultations and follow-ups.
- Check in an appointment or start a consultation directly from the dashboard.

## 3. Patients

- Registration with name, gender, age or date of birth, phone, email, address, blood group, emergency contact and notes.
- Automatic permanent patient ID, such as `PAT-2026-00001`, in a format the administrator can change.
- Duplicate warning when the name matches along with the phone number or date of birth. Staff can still register the
  patient after confirming it is a different person.
- Search by name, patient ID or phone from any page (press `/` to jump to the search box).
- Filters for gender, registration date, doctor and visit date.
- Age stays current. It comes from the date of birth, or the recorded age moves forward each year.
- Patient profile with tabs: Overview, Medical History, Visits, Consultations, Prescriptions, Medications,
  Laboratory Reports and Timeline.
- Timeline that puts all of a patient's events in date order.
- Active allergies shown as an alert at the top of the profile for users with clinical access.
- Printable profile and a full medical history PDF.
- Archive and restore. Archiving hides the patient but keeps all their records.

## 4. Medical history

- Conditions, previous diseases, surgeries and family history, with status, dates, relation and notes.
- Allergies by type (drug, food, environmental, other) and severity, with the reaction.
- Medicines from other doctors or sources, kept separate from the clinic's own prescriptions.
- Free-text clinical notes.
- A change log for every entry. Removing an entry needs a reason, and the entry stays in the log.

## 5. Appointments

- Booking by patient, doctor, date, time slot, type and reason.
- Time slots follow the clinic's opening hours and slot length.
- A doctor cannot be booked twice at the same time.
- Every booking gets a token number. Numbers start at 1 each day for each doctor, in booking order.
- Moving an appointment to another day or doctor gives it a new token. Changing only the time keeps it, and cancelled
  numbers are not reused.
- A token slip for thermal printers opens after booking and can be reprinted. It fits 80 mm or 58 mm rolls and leaves out
  the patient's phone number and reason for visit.
- Statuses: Scheduled, Confirmed, Checked In, Completed, Cancelled and No Show. Cancelling needs a reason.
- Rescheduling while the appointment is still scheduled or confirmed.
- One-click check-in, which creates the visit.
- List with patient search and filters for status, doctor and date.

## 6. Visits and waiting room

- Visit types: walk-in, appointment, follow-up, medication review and emergency.
- Each visit records the doctor, arrival time, main complaint and front-desk notes, and gets its own number.
- Statuses: Waiting, In Consultation, Completed and Cancelled.
- A visit can be cancelled with a reason only while it is waiting and has no consultation.
- One visit can hold consultations from more than one doctor.
- Booked patients show their token number in the waiting room. Walk-ins do not get a token.

## 7. Consultations

- One screen for symptoms, vital signs, examination findings, diagnosis, treatment plan, prescription, lab tests,
  follow-up and private doctor's notes.
- Vital signs: blood pressure, pulse, temperature, oxygen saturation, breathing rate, weight and height, with
  automatic BMI.
- Side panel with the patient's allergies, history, current medicines, last 5 consultations, last 5 prescriptions
  and recent lab reports.
- Save as draft (also `Ctrl+S`), discard a draft, or complete. A diagnosis is required to complete.
- Completed consultations are locked. The doctor who wrote one can correct it through an amendment that needs a
  reason and keeps the old and new values.
- List with search by patient, consultation number or diagnosis.

## 8. Prescriptions

- Up to 30 medicines on each prescription, picked from the catalogue or typed in.
- For each medicine: strength, dosage, route, frequency, timing, duration, quantity and instructions.
- Reminder listing the patient's active allergies while prescribing. It does not compare them with the chosen medicines.
- Copy medicines from an earlier prescription.
- Templates that a doctor can keep private or share with other doctors.
- Finalised prescriptions cannot be edited. A change creates a new version with a reason, and the old version is kept.
- Repeat prescriptions: a doctor chooses the medicines, adjusts dose or duration, and gives a reason. The new
  prescription links back to the original.
- Full-page A4 PDF with the clinic logo, doctor, token number, patient details, vital signs, clinical notes, requested
  tests, diagnosis, medicines, instructions, next visit and signature line. Private doctor's notes are never printed.
- The PDF opens by itself when a consultation with medicines is completed, or a repeat or amendment is finalised.
- List with filters for status, doctor, date and type (new, repeat or amendment).

**Medicine catalogue:** name, generic name, form, strength, default route and manufacturer. Medicines can be made
inactive. The catalogue does not track stock or prices.

## 9. Medications

- Each finalised medicine becomes a course with a start date, number of days and expected end date.
- Statuses: Active, On Hold, Completed and Discontinued. Holding or discontinuing needs a reason.
- Clinic-wide list with search, a status filter and a filter for courses ending soon.
- History of every repeated medicine, with the reason and the doctor who authorised it.

## 10. Follow-ups

- Created automatically from the follow-up date in a completed consultation.
- Statuses: Pending, Completed, Missed and Cancelled. Overdue follow-ups are highlighted.
- Closed automatically when the patient completes a consultation on or after the due date, or up to 3 days before it.
- Reception can book an appointment directly from the list.
- Filters for status, doctor and date.

## 11. Laboratory

- Test catalogue with common tests already included, grouped by category. Tests can be added, edited or made inactive.
- Doctors request tests from the consultation or the patient profile, using the catalogue or a custom test name.
- Priorities: Routine, Urgent and Stat. Stat and urgent requests are listed first.
- Request statuses: Requested, Sample Collected, Processing, Completed, Reviewed and Cancelled.
- Report upload as PDF, JPG or PNG, up to 10 MB by default. The file's real content is checked as well as its extension.
- Reports from outside laboratories can be uploaded without a request.
- Preview and download in the browser. Files are private and open only for users with lab access.
- Doctors mark reports as reviewed and add notes.

## 12. Reports and exports

| Report | What it shows |
|---|---|
| Patient Registration | Patients registered in the period |
| Daily Patient Visits | Visits per day by outcome |
| Monthly Patient Visits | Visits per month by outcome |
| Doctor-wise Consultation | Consultations, prescriptions and lab requests per doctor |
| Appointment | Appointments and their outcome |
| Prescription History | Finalised prescriptions with their medicines |
| Medication Continuation | Medicine courses and expected end dates |
| Repeat Prescription | Repeated medicines, reason and authorising doctor |
| Laboratory Summary | Requests per test and their progress |
| Follow-up | Planned follow-ups and their status |

- Every report has a date range. Depending on the report, it can also be filtered by doctor, patient, status or gender.
- Export to Excel, CSV or PDF, or open a print view. Listing reports are limited to 10,000 rows.
- Reports are for administrators only.

## 13. Notifications

- Bell icon with an unread count, plus a full notifications page.
- Users who can upload lab reports are told about new test requests.
- The requesting doctor is told when a lab report is uploaded.
- Notifications appear inside the application only. They need the queue worker to be running (`php artisan queue:work`).

## 14. Clinic settings

- Clinic name, logo, address, phone, email, website and registration number.
- Prescription header, footer and default doctor information.
- Patient ID prefix, format and number of digits, with a live preview.
- Opening hours, slot length and appointment types.
- Token slip: paper width, print window after booking on or off, and footer line.
- Time zone, date format and 12-hour or 24-hour time.

## 15. Audit log and security

- Log of logins, failed logins, record changes, status changes, token slips, prescription and history PDFs, report exports, and
  lab file views, with user, time and IP address.
- Filters for user, action, record type, patient and date.
- Old and new values are kept for changes. Passwords and tokens are never logged.
- Permissions are checked on the server for every action, not only hidden in the menu.
- Pages for signed-in users are not stored in the browser cache.
- The database blocks hard deletion of records that other clinical records depend on.

## 16. Automatic jobs and backups

- Every night at 00:15, finished medicine courses are marked completed, and follow-ups more than 30 days overdue are
  marked missed.
- Optional nightly backup of the database and uploaded files. It is off by default (`BACKUP_ENABLED=true` turns it on).
- Both need the Laravel scheduler to be running (`php artisan schedule:work` or cron).
- Demo data seeder with 40 invented patients, two months of history and a live queue for the day it runs. It is meant for
  a separate database and refuses to run in production or beside other patients. Steps are in [README.md](README.md).
- Docker setup and a GitHub Actions workflow for tests and deployment. See [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).

## 17. Not included yet

No code for these was found in the Laravel application:

- Billing, invoices, payments and expenses
- Pharmacy stock, purchasing and medicine sales
- SMS, WhatsApp or email reminders
- Online booking or a patient login
- "Forgot password" by email (an administrator resets passwords)
- Two-factor login
- Multiple branches
- Doctor schedules, leave or days off (all doctors share the clinic's hours)
- A public API for mobile apps or other systems
- More than one interface language
