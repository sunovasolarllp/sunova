<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

session_start();

$action = $_GET['action'] ?? $_GET['endpoint'] ?? '';

// 1. Status
if ($action === 'status') {
    $connected = !empty($_SESSION['account_email']) && !empty($_SESSION['account_password']);
    echo json_encode([
        'connected' => $connected,
        'email' => $connected ? $_SESSION['account_email'] : null,
        'provider' => $_SESSION['account_provider'] ?? 'm365',
        'imapHost' => $_SESSION['account_imapHost'] ?? 'outlook.office365.com',
        'smtpHost' => $_SESSION['account_smtpHost'] ?? 'smtp.office365.com'
    ]);
    exit();
}

// 2. Connect
if ($action === 'connect' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $provider = trim($input['provider'] ?? 'm365');
    $email = trim($input['email'] ?? '');
    $password = trim($input['password'] ?? '');

    $defaultImap = ($provider === 'm365') ? 'outlook.office365.com' : 'imap.hostinger.com';
    $defaultSmtp = ($provider === 'm365') ? 'smtp.office365.com' : 'smtp.hostinger.com';

    $imapHost = trim($input['imapHost'] ?? $defaultImap);
    $imapPort = intval($input['imapPort'] ?? 993);
    $smtpHost = trim($input['smtpHost'] ?? $defaultSmtp);
    $smtpPort = intval($input['smtpPort'] ?? ($provider === 'm365' ? 587 : 465));

    if (empty($email) || empty($password)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Email and password are required.']);
        exit();
    }

    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
        ]
    ]);

    $socket = @stream_socket_client("ssl://{$imapHost}:{$imapPort}", $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);

    if (!$socket) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => "Cannot connect to IMAP server ({$imapHost}:{$imapPort}): {$errstr} ({$errno})"
        ]);
        exit();
    }

    $greeting = fgets($socket, 1024);
    $tag = "A001";
    fwrite($socket, "{$tag} LOGIN \"{$email}\" \"{$password}\"\r\n");

    $response = '';
    while (!feof($socket)) {
        $line = fgets($socket, 1024);
        $response .= $line;
        if (strpos($line, "{$tag} OK") !== false || strpos($line, "{$tag} NO") !== false || strpos($line, "{$tag} BAD") !== false) {
            break;
        }
    }

    fwrite($socket, "A002 LOGOUT\r\n");
    fclose($socket);

    if (strpos($response, "{$tag} OK") !== false) {
        $_SESSION['account_email'] = $email;
        $_SESSION['account_password'] = $password;
        $_SESSION['account_provider'] = $provider;
        $_SESSION['account_imapHost'] = $imapHost;
        $_SESSION['account_imapPort'] = $imapPort;
        $_SESSION['account_smtpHost'] = $smtpHost;
        $_SESSION['account_smtpPort'] = $smtpPort;

        echo json_encode([
            'success' => true,
            'email' => $email,
            'provider' => $provider,
            'message' => 'Successfully connected to mailbox!'
        ]);
    } else {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'Authentication failed. Please check your email credentials. If using Microsoft 365 with MFA, ensure an App Password is used and IMAP is enabled in M365 Admin.'
        ]);
    }
    exit();
}

// 3. Disconnect
if ($action === 'disconnect') {
    unset($_SESSION['account_email']);
    unset($_SESSION['account_password']);
    unset($_SESSION['account_provider']);
    echo json_encode(['success' => true]);
    exit();
}

// 4. Fetch Emails
if ($action === 'emails') {
    $email = $_SESSION['account_email'] ?? null;
    $password = $_SESSION['account_password'] ?? null;
    $imapHost = $_SESSION['account_imapHost'] ?? 'outlook.office365.com';

    if (!$email || !$password) {
        http_response_code(400);
        echo json_encode(['error' => 'Not connected to any email account yet.']);
        exit();
    }

    $folder = strtolower($_GET['folder'] ?? 'inbox');
    $mailboxName = 'INBOX';
    if ($folder === 'sent') $mailboxName = 'Sent';
    if ($folder === 'junk') $mailboxName = 'Junk';

    if (function_exists('imap_open')) {
        $mbox = @imap_open("{{$imapHost}:993/imap/ssl}{$mailboxName}", $email, $password);
        if ($mbox) {
            $numMessages = imap_num_msg($mbox);
            $limit = min(intval($_GET['limit'] ?? 25), 30);
            $start = max(1, $numMessages - $limit + 1);

            $messages = [];
            for ($i = $numMessages; $i >= $start; $i--) {
                $header = imap_headerinfo($mbox, $i);
                $subject = isset($header->subject) ? mb_decode_mimeheader($header->subject) : '(No Subject)';
                $from = $header->from[0] ?? null;
                $senderName = $from ? (isset($from->personal) ? mb_decode_mimeheader($from->personal) : $from->mailbox) : 'Unknown';
                $senderEmail = $from ? ($from->mailbox . '@' . $from->host) : '';

                $body = imap_fetchbody($mbox, $i, 1.2);
                if (empty($body)) $body = imap_fetchbody($mbox, $i, 1);
                if (empty($body)) $body = imap_body($mbox, $i);

                $bodyText = strip_tags($body);
                $preview = substr(preg_replace('/\s+/', ' ', $bodyText), 0, 100);

                $isUnread = ($header->Unseen == 'U' || $header->Recent == 'N');
                $isFlagged = ($header->Flagged == 'F');

                $date = isset($header->udate) ? date('M j', $header->udate) : 'Recent';
                $timestamp = isset($header->udate) ? ($header->udate * 1000) : (time() * 1000);

                $messages[] = [
                    'id' => "remote-{$i}",
                    'sender' => [
                        'name' => $senderName,
                        'email' => $senderEmail,
                        'avatarColor' => 'bg-[#0078d4]',
                    ],
                    'recipients' => [['name' => 'You', 'email' => $email]],
                    'subject' => $subject,
                    'preview' => $preview,
                    'body' => nl2br($body),
                    'date' => $date,
                    'timestamp' => $timestamp,
                    'isUnread' => $isUnread,
                    'isFlagged' => $isFlagged,
                    'isPinned' => false,
                    'folder' => $folder,
                    'tab' => 'focused',
                    'hasAttachments' => false,
                ];
            }
            imap_close($mbox);
            echo json_encode(['success' => true, 'emails' => $messages]);
            exit();
        }
    }

    echo json_encode(['success' => true, 'emails' => []]);
    exit();
}

// 5. Send Email
if ($action === 'send' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = $_SESSION['account_email'] ?? null;
    if (!$email) {
        http_response_code(400);
        echo json_encode(['error' => 'Not authenticated.']);
        exit();
    }

    $input = json_decode(file_get_contents('php://input'), true);
    $recipients = $input['recipients'] ?? [];
    $subject = $input['subject'] ?? '(No subject)';
    $body = $input['body'] ?? '';

    $toEmails = [];
    foreach ($recipients as $r) {
        $toEmails[] = is_string($r) ? $r : ($r['email'] ?? '');
    }
    $to = implode(', ', array_filter($toEmails));

    $headers = [
        "MIME-Version: 1.0",
        "Content-type: text/html; charset=UTF-8",
        "From: {$email}",
        "Reply-To: {$email}",
        "X-Mailer: Outlook 365 Web Mail Client"
    ];

    @mail($to, $subject, $body, implode("\r\n", $headers));
    echo json_encode(['success' => true, 'message' => "Dispatched to {$to}"]);
    exit();
}

echo json_encode(['status' => 'Email Bridge active']);
