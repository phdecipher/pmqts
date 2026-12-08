<?php
// Copy this file to config/mail.local.php. That file is ignored by Git.
// For Gmail, enable 2-Step Verification and create a Google app password.
// Enter the Gmail address and app password below; never commit or share the password.
// Environment variables listed in config/mailer.php take precedence over this file.
return [
  'host' => 'smtp.gmail.com',
  'port' => 587,
  'encryption' => 'tls',
  'user' => '',
  'password' => '',
  'from' => '', // Use the Gmail address above.
  'from_name' => 'PMQTS',
  'app_url' => '', // Set the externally accessible application URL, e.g. https://example.com/pmqts.
];
