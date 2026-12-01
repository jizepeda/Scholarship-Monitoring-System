# Gmail correction notifications

1. Run `composer install` in the project directory.
2. Create a Google App Password for the Gmail account that will send OSAS messages.
3. Copy `.htaccess.example` to `.htaccess`, replace the two example values, and restart Apache.

When a coordinator saves a document as needing correction, the student receives an in-portal notice and an email with the requirement and remark. If Gmail is not configured or delivery fails, the coordinator sees an error while the in-portal notice remains available.
