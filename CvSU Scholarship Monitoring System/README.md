# CvSU Bacoor Scholarship and Monitoring System

Plain PHP, MySQL, HTML, CSS, and JavaScript prototype. The public scholarship listings and announcements, applications, logins, and coordinator updates use the MySQL database; phpMyAdmin is the tool for creating and viewing that database. Students apply without creating portal accounts; coordinators create grantee accounts after verification. The supplied HTML mockup contained hard-coded demo records and passwords, which are not used by this PHP application.

## Run with XAMPP on Windows

1. Copy the project into `C:\xampp\htdocs\scholarship_system`.
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. In a browser, open `http://localhost/phpmyadmin/`.
4. Choose **Import**, select `C:\xampp\htdocs\scholarship_system\database\schema.sql`, and click **Import**. This creates a separate `scholarship_system_v3` database so earlier databases are not overwritten.
5. In VS Code, open `C:\xampp\htdocs\scholarship_system\config.php`. The default database name is `scholarship_system_v3`; change the host, username, or password only if your local MySQL settings differ.
6. Create a coordinator password hash in **Command Prompt** (not phpMyAdmin):

   ```bat
   C:\xampp\php\php.exe -r "echo password_hash('ChooseYourOwnPassword123', PASSWORD_DEFAULT), PHP_EOL;"
   ```

7. In phpMyAdmin, select the `scholarship_system_v3` database, open the **SQL** tab, and insert a coordinator. Replace `<HASH>` with the generated hash:

   ```sql
   INSERT INTO coordinator (full_name, position, office, username, password_hash)
   VALUES ('Scholarship Coordinator', 'Coordinator', 'OSAS', 'coordinator', '<HASH>');
   ```

8. Open the system at `http://localhost/scholarship_system/`. Students submit their official student-record details from the public program pages; academic eligibility is verified from their physical documents. Students do not create portal accounts themselves. The coordinator reviews each application and its physical-document checklist, approves eligible grantees, then creates their portal account and securely shares the initial password.

In **Grantee Accounts**, only approved applicants with all physical requirements submitted are listed. **Preview & Create** generates a temporary password; Gmail delivery is not configured, so share it securely with the student. **Grantee Monitoring** supports program, term, and student search filters, and evaluations are saved to the selected academic term.

To view the ERD, open `C:\xampp\htdocs\scholarship_system\database\erd.html` in VS Code, then use **Open with Live Server** or open that file in a browser. The system code's monitoring GWA and expanded LOA states are included in the new SQL schema.

## Updated ERD

Compared with the first portal draft, the schema adds normalized degree/year/enrollment-status lookups, student account approval state, an active academic term, richer scholarship-program details, application date and office-notified fields, and monitoring/document/leave remarks and statuses. The announcement entity now includes an optional recipient student and application reference so an approved application can create a private acceptance announcement rather than exposing it to all students.
