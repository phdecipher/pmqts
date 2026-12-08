<?php
require_once __DIR__ . '/../config/mailer.php';
date_default_timezone_set('Asia/Manila');

function expect_notification_email(bool $condition, string $message): void
{
  if (!$condition) {
    throw new RuntimeException($message);
  }
}

$content = build_notification_email(
  'Alex <Admin>',
  'Requisition & review',
  "First line <script>\nSecond line",
  'https://example.test/pmqts/pages/requisitions.php?id=4&status=ready',
  '2026-12-08 07:30:00'
);
expect_notification_email(str_contains($content['text'], 'Requisition & review') && str_contains($content['text'], 'Dec 8, 2026 at 7:30 AM'), 'Plain text must include the title and notification time.');
expect_notification_email(str_contains($content['text'], 'First line <script>') && str_contains($content['text'], 'View details in PMQTS: https://example.test/'), 'Plain text must include the original message and link.');
expect_notification_email(str_contains($content['html'], 'Alex &lt;Admin&gt;') && str_contains($content['html'], 'Requisition &amp; review'), 'Recipient and title must be escaped in HTML.');
expect_notification_email(str_contains($content['html'], 'First line &lt;script&gt;<br>') && !str_contains($content['html'], '<script>'), 'Message text must be escaped while retaining line breaks.');
expect_notification_email(str_contains($content['html'], '?id=4&amp;status=ready'), 'HTML link must be escaped.');

$withoutLink = build_notification_email('', 'Update', 'Something changed.', '', '2026-12-08 07:30:00');
expect_notification_email(str_contains($withoutLink['text'], 'Hello,') && str_contains($withoutLink['html'], 'Hello,'), 'Empty names should use a generic greeting.');
expect_notification_email(!str_contains($withoutLink['text'], 'View details in PMQTS:') && !str_contains($withoutLink['html'], 'View details in PMQTS</a>'), 'Messages without a link must not show a view-details button.');
echo "Notification email template tests passed.\n";
