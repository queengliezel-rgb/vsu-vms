<?php
session_start();
require_once 'config.php';
require_once 'audit_helper.php';

$error = '';
$success = false;
$new_visitor = null;
$email_notice = '';

// Detect if an admin is currently logged in
$is_admin_session = isset($_SESSION['user_id']) && (($_SESSION['role'] ?? '') === 'admin');

// Preserve submitted form values if validation fails
$form_data = [
    'full_name'  => trim($_POST['full_name'] ?? ''),
    'contact_no' => trim($_POST['contact_no'] ?? ''),
    'office'     => trim($_POST['office'] ?? ''),
    'purpose'    => trim($_POST['purpose'] ?? ''),
    'address'    => trim($_POST['address'] ?? ''),
    'sex'        => trim($_POST['sex'] ?? ''),
    'email'      => trim($_POST['email'] ?? ''),
];

/**
 * Send registration confirmation email to the visitor via Resend HTTPS API (port 443).
 */
function sendVisitorRegistrationEmail(string $toEmail, string $fullName, string $visitorId, string $office, string $purpose): array
{
    $apiKey = trim((string)(getenv('RESEND_API_KEY') ?: ($_ENV['RESEND_API_KEY'] ?? '')));
    $fromEmail = trim((string)(getenv('MAIL_FROM') ?: ($_ENV['MAIL_FROM'] ?? 'onboarding@resend.dev')));
    $fromName = trim((string)(getenv('MAIL_FROM_NAME') ?: ($_ENV['MAIL_FROM_NAME'] ?? 'VSU Visitor Management System')));

    if ($apiKey === '') {
        error_log("Resend skipped: RESEND_API_KEY is not configured.");
        return [
            'sent' => false,
            'message' => 'Account created, but email notification is not configured yet (missing RESEND_API_KEY).'
        ];
    }

    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return [
            'sent' => false,
            'message' => 'Account created, but no valid recipient email address was provided.'
        ];
    }

    if (!function_exists('curl_init')) {
        error_log("Resend skipped: PHP cURL extension is not enabled.");
        return [
            'sent' => false,
            'message' => ''
        ];
    }

    $subject = "VSU VMS - Visitor Account & QR Pass Confirmation";
    $bodyText = "Hello {$fullName},\n\n"
              . "Your Visayas State University Visitor Management System account has been created.\n\n"
              . "Visitor ID: {$visitorId}\n"
              . "Office to Visit: {$office}\n"
              . "Purpose: {$purpose}\n\n"
              . "Please log in to the Visitor Portal using your registered email and password to view or print your QR pass.\n\n"
              . "Visayas State University - Visitor Management System";

    $bodyHtml = "<div style='font-family: Arial, sans-serif; line-height: 1.5; color: #222;'>"
              . "<h2 style='color: #0f5132; margin-bottom: 8px;'>VSU Visitor Management System</h2>"
              . "<p>Hello <strong>" . htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') . "</strong>,</p>"
              . "<p>Your visitor account has been registered successfully. Here are your pass details:</p>"
              . "<ul>"
              . "<li><strong>Visitor ID:</strong> " . htmlspecialchars($visitorId, ENT_QUOTES, 'UTF-8') . "</li>"
              . "<li><strong>Office to Visit:</strong> " . htmlspecialchars($office, ENT_QUOTES, 'UTF-8') . "</li>"
              . "<li><strong>Purpose of Visit:</strong> " . htmlspecialchars($purpose, ENT_QUOTES, 'UTF-8') . "</li>"
              . "</ul>"
              . "<p>You can now log in to the Visitor Portal using your registered email address and password to access your QR code.</p>"
              . "</div>";

    $payload = [
        'from'    => "{$fromName} <{$fromEmail}>",
        'to'      => [$toEmail],
        'subject' => $subject,
        'html'    => $bodyHtml,
        'text'    => $bodyText,
    ];

    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload),
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($curlError !== '') {
        error_log("Resend cURL error for {$toEmail}: {$curlError}");
        return [
            'sent' => false,
            'message' => 'Account created, but email delivery failed due to a network error.'
        ];
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        error_log("Resend API error (HTTP {$httpCode}) for {$toEmail}: {$response}");
        return [
            'sent' => false,
            'message' => ''
        ];
    }

    return [
        'sent' => true,
        'message' => 'A confirmation email has been sent to ' . $toEmail . '.'
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name          = $form_data['full_name'];
    $contact_no         = $form_data['contact_no'];
    $office             = $form_data['office'];
    $purpose            = $form_data['purpose'];
    $address            = $form_data['address'];
    $sex                = $form_data['sex'];
    $email              = strtolower($form_data['email']);
    $password           = $_POST['password'] ?? '';
    $c_password         = $_POST['confirm_password'] ?? '';
    $profile_pic_base64 = trim($_POST['profile_pic_base64'] ?? '');

    // Extract email domain to verify real mail server MX records
    $email_domain = substr(strrchr($email, "@"), 1);

    // 1. Check that all required fields marked with (*) are filled
    if (
        $full_name === '' ||
        $contact_no === '' ||
        $office === '' ||
        $purpose === '' ||
        $address === '' ||
        $sex === '' ||
        $email === '' ||
        $password === '' ||
        $c_password === ''
    ) {
        $error = "Please fill in all required fields marked with an asterisk (*).";
    }
    // 2. Validate email format and check that the email domain has MX records
    elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || !$email_domain || !checkdnsrr($email_domain, 'MX')) {
        $error = "Please enter a valid, active email address (e.g., name@gmail.com).";
    }
    // 3. Enforce strictly 11 numeric digits for contact number
    elseif (!preg_match('/^[0-9]{11}$/', $contact_no)) {
        $error = "Contact number must be strictly 11 digits (e.g., 09123456789).";
    }
    // 4. Enforce alphanumeric password (at least 8 chars, containing letters and numbers)
    elseif (!preg_match('/^(?=.*[A-Za-z])(?=.*[0-9])[A-Za-z0-9]{8,}$/', $password)) {
        $error = "Password must be at least 8 alphanumeric characters and include both letters and numbers.";
    }
    // 5. Ensure password and confirm password match
    elseif ($password !== $c_password) {
        $error = "Password and confirm password do not match!";
    }
    // 6. Ensure a profile picture has been captured from camera or chosen from gallery
    elseif ($profile_pic_base64 === '') {
        $error = "Please select the Camera or Gallery icon to add your profile picture before submitting.";
    } else {
        // Check if email is already registered
        $check_stmt = $pdo->prepare("SELECT id FROM visitors WHERE email = ? LIMIT 1");
        $check_stmt->execute([$email]);

        if ($check_stmt->fetch()) {
            $error = "This email address is already registered. Please log in or use another email.";
        } else {
            // Generate unique Visitor ID and securely hash password
            $visitor_id = "VSU-V-" . date('Ymd') . "-" . rand(100, 999);
            $hashed_password = password_hash($password, PASSWORD_DEFAULT);

            // Normalize Base64 image data URI
            if (strpos($profile_pic_base64, 'data:image/') === 0) {
                $profile_pic = $profile_pic_base64;
            } else {
                $profile_pic = 'data:image/png;base64,' . $profile_pic_base64;
            }

            // Insert visitor record into database
            $stmt = $pdo->prepare("INSERT INTO visitors (visitor_id, full_name, contact_no, purpose, office_to_visit, address, sex, email, password, profile_pic) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

            if ($stmt->execute([$visitor_id, $full_name, $contact_no, $purpose, $office, $address, $sex, $email, $hashed_password, $profile_pic])) {
                $success = true;
                $new_visitor = [
                    'visitor_id'  => $visitor_id,
                    'full_name'   => $full_name,
                    'office'      => $office,
                    'purpose'     => $purpose,
                    'email'       => $email,
                    'profile_pic' => $profile_pic
                ];

                // Record registration in audit logs
                if ($is_admin_session) {
                    logAuditEvent(
                        $pdo,
                        'ADMIN_REGISTER_VISITOR',
                        "Registered visitor {$full_name} ({$visitor_id}) for {$office}."
                    );
                } else {
                    logAuditEvent(
                        $pdo,
                        'VISITOR_SELF_REGISTER',
                        "New visitor self-registered: {$full_name} ({$visitor_id}) for {$office}."
                    );
                }

                // Send notification to the visitor's registered email account via Resend
                $mail_result = sendVisitorRegistrationEmail($email, $full_name, $visitor_id, $office, $purpose);
                $email_notice = $mail_result['message'];
            } else {
                $error = "An error occurred during registration. Please try again.";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>VSU Visitor Portal - Create Account</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <style>
        :root {
            --vsu-green: #0f5132;
            --vsu-light-green: #198754;
            --vsu-gold: #ffc107;
            --vsu-gold-hover: #e0a800;
            --bg-color: #f3f6f4;
        }

        body {
            background-color: var(--bg-color);
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            padding: 40px 20px;
            margin: 0;
        }

        .register-card {
            background: #ffffff;
            border-radius: 16px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.05);
            width: 100%;
            max-width: 650px;
            padding: 40px;
            border: 1px solid #e9ecef;
        }

        .brand-header {
            font-weight: 800;
            font-size: 0.95rem;
            color: var(--vsu-green);
            letter-spacing: 0.5px;
            margin-bottom: 20px;
        }

        .brand-header span {
            color: var(--vsu-gold);
        }

        .form-title {
            font-weight: 700;
            color: #1a1a1a;
            font-size: 1.8rem;
            margin-bottom: 6px;
        }

        .form-subtitle {
            color: #6c757d;
            font-size: 0.9rem;
            margin-bottom: 25px;
        }

        .form-label {
            font-weight: 600;
            color: #333;
            font-size: 0.85rem;
            margin-bottom: 6px;
        }

        .form-control, .form-select {
            padding: 11px 14px;
            border-radius: 8px;
            border: 1px solid #ced4da;
            font-size: 0.92rem;
        }

        .form-control:focus, .form-select:focus {
            border-color: var(--vsu-light-green);
            box-shadow: 0 0 0 0.2rem rgba(25, 135, 84, 0.15);
        }

        .btn-gold {
            background-color: var(--vsu-gold);
            color: #000;
            font-weight: 700;
            padding: 12px;
            border-radius: 8px;
            border: none;
            width: 100%;
            font-size: 0.95rem;
            transition: background-color 0.2s;
        }

        .btn-gold:hover {
            background-color: var(--vsu-gold-hover);
            color: #000;
        }

        .link-green {
            color: var(--vsu-light-green);
            font-weight: 600;
            text-decoration: none;
        }

        .link-green:hover {
            text-decoration: underline;
        }

        .pic-icon-btn {
            background: transparent;
            border: none;
            padding: 4px;
            line-height: 1;
            cursor: pointer;
            transition: transform 0.18s ease, filter 0.18s ease;
            filter: drop-shadow(0 4px 8px rgba(0, 0, 0, 0.16));
        }

        .pic-icon-btn:hover {
            transform: scale(1.12);
            filter: drop-shadow(0 6px 12px rgba(0, 0, 0, 0.24));
        }

        .pic-icon-btn:active {
            transform: scale(0.97);
        }

        #qrcode img,
        #qrcode canvas {
            display: block;
            margin: 0 auto;
        }

        @media (max-width: 575.98px) {
            body {
                padding: 20px 12px;
            }

            .register-card {
                padding: 24px 18px;
                border-radius: 14px;
            }

            .form-title {
                font-size: 1.45rem;
            }

            #video {
                height: 180px;
            }
        }
    </style>
</head>
<body>

<div class="register-card">
    <div class="brand-header d-flex justify-content-between align-items-center">
        <div>VSU <span>VISITOR TRACK</span></div>
        <?php if ($is_admin_session): ?>
            <span class="badge bg-success"><i class="fa-solid fa-user-shield me-1"></i> Admin Registration Mode</span>
        <?php endif; ?>
    </div>

    <?php if (!$success): ?>
        <h1 class="form-title"><?= $is_admin_session ? 'Register a visitor' : 'Create your visitor account' ?></h1>
        <p class="form-subtitle">
            <?= $is_admin_session
                ? 'Register a guest account and generate a QR pass on behalf of the visitor.'
                : 'Use your active email address and details to register and receive your pass confirmation.' ?>
            Required fields are marked with <span class="text-danger fw-bold">*</span>.
        </p>

        <!-- Error message banner -->
        <?php if ($error): ?>
            <div class="alert alert-danger py-2 px-3 mb-3 text-center small border-0 rounded-3">
                <i class="fa-solid fa-triangle-exclamation me-1"></i> <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" id="registrationForm" novalidate>
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label">Full Name <span class="text-danger">*</span></label>
                    <input type="text" name="full_name" class="form-control" value="<?= htmlspecialchars($form_data['full_name']) ?>" required>
                    <div class="invalid-feedback small">Please enter your full name.</div>
                </div>
                <div class="col-md-6 mb-3">
                    <!-- Strictly 11-digit contact number -->
                    <label class="form-label">Contact Number (11 digits) <span class="text-danger">*</span></label>
                    <input
                        type="tel"
                        name="contact_no"
                        id="contact_no"
                        class="form-control"
                        placeholder="09XXXXXXXXX"
                        maxlength="11"
                        pattern="[0-9]{11}"
                        inputmode="numeric"
                        value="<?= htmlspecialchars($form_data['contact_no']) ?>"
                        required
                    >
                    <div class="form-text small text-muted">Must be strictly 11 digits.</div>
                    <div class="invalid-feedback small">Contact number must be strictly 11 digits.</div>
                </div>
            </div>

            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label">Office / Department to Visit <span class="text-danger">*</span></label>
                    <input type="text" name="office" class="form-control" placeholder="e.g., Office of the Registrar" value="<?= htmlspecialchars($form_data['office']) ?>" required>
                    <div class="invalid-feedback small">Please enter the office or department to visit.</div>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Purpose of Visit <span class="text-danger">*</span></label>
                    <input type="text" name="purpose" class="form-control" placeholder="e.g., Document Submission" value="<?= htmlspecialchars($form_data['purpose']) ?>" required>
                    <div class="invalid-feedback small">Please enter your purpose of visit.</div>
                </div>
            </div>

            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label">Address <span class="text-danger">*</span></label>
                    <textarea name="address" class="form-control" rows="1" placeholder="Enter complete address" required><?= htmlspecialchars($form_data['address']) ?></textarea>
                    <div class="invalid-feedback small">Please enter your complete address.</div>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Sex <span class="text-danger">*</span></label>
                    <select name="sex" class="form-select" required>
                        <option value="">Select Sex</option>
                        <option value="Male" <?= $form_data['sex'] === 'Male' ? 'selected' : '' ?>>Male</option>
                        <option value="Female" <?= $form_data['sex'] === 'Female' ? 'selected' : '' ?>>Female</option>
                        <option value="Other" <?= $form_data['sex'] === 'Other' ? 'selected' : '' ?>>Other</option>
                    </select>
                    <div class="invalid-feedback small">Please select your sex.</div>
                </div>
            </div>

            <div class="mb-3">
                <!-- Real email address used for login and notification -->
                <label class="form-label">Email Address (for Login & Notification) <span class="text-danger">*</span></label>
                <input type="email" name="email" id="emailInput" class="form-control" placeholder="yourname@gmail.com" value="<?= htmlspecialchars($form_data['email']) ?>" required>
                <div class="form-text small text-muted">We will send your account and pass confirmation to this email.</div>
                <div class="invalid-feedback small">Please enter a valid email address.</div>
            </div>

            <div class="row">
                <div class="col-md-6 mb-3">
                    <!-- Alphanumeric password requirement -->
                    <label class="form-label">Password (Alphanumeric) <span class="text-danger">*</span></label>
                    <input
                        type="password"
                        name="password"
                        id="passwordInput"
                        class="form-control"
                        minlength="8"
                        pattern="(?=.*[A-Za-z])(?=.*[0-9])[A-Za-z0-9]{8,}"
                        required
                    >
                    <div class="form-text small text-muted">At least 8 characters with letters &amp; numbers.</div>
                    <div class="invalid-feedback small">Use at least 8 alphanumeric characters (letters and numbers).</div>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Confirm Password <span class="text-danger">*</span></label>
                    <input type="password" name="confirm_password" id="confirmPasswordInput" class="form-control" required>
                    <div class="invalid-feedback small">Please confirm your password.</div>
                </div>
            </div>

            <div class="mb-4">
                <label class="form-label fw-bold">Profile Picture <span class="text-danger">*</span></label>
                <div class="text-center border p-3 rounded bg-light">
                    <!-- Realistic Full-Color Camera & Gallery Icons Only -->
                    <div class="d-flex justify-content-center align-items-center gap-4 mb-2">
                        <button type="button" id="cameraIconBtn" class="pic-icon-btn" aria-label="Camera" title="Camera">
                            <svg width="48" height="48" viewBox="0 0 64 64" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <defs>
                                    <linearGradient id="camBody" x1="8" y1="16" x2="56" y2="52" gradientUnits="userSpaceOnUse">
                                        <stop offset="0%" stop-color="#4B5563"/>
                                        <stop offset="50%" stop-color="#1F2937"/>
                                        <stop offset="100%" stop-color="#111827"/>
                                    </linearGradient>
                                    <linearGradient id="camTop" x1="20" y1="10" x2="44" y2="20" gradientUnits="userSpaceOnUse">
                                        <stop offset="0%" stop-color="#E5E7EB"/>
                                        <stop offset="100%" stop-color="#9CA3AF"/>
                                    </linearGradient>
                                    <radialGradient id="camLens" cx="32" cy="34" r="14" gradientUnits="userSpaceOnUse">
                                        <stop offset="0%" stop-color="#38BDF8"/>
                                        <stop offset="45%" stop-color="#1D4ED8"/>
                                        <stop offset="80%" stop-color="#0F172A"/>
                                        <stop offset="100%" stop-color="#020617"/>
                                    </radialGradient>
                                    <linearGradient id="lensRim" x1="18" y1="20" x2="46" y2="48" gradientUnits="userSpaceOnUse">
                                        <stop offset="0%" stop-color="#F3F4F6"/>
                                        <stop offset="50%" stop-color="#9CA3AF"/>
                                        <stop offset="100%" stop-color="#4B5563"/>
                                    </linearGradient>
                                </defs>
                                <!-- Shutter button -->
                                <rect x="12" y="13" width="8" height="4" rx="1.5" fill="#FBBF24"/>
                                <!-- Top prism housing -->
                                <path d="M22 17L25 11H39L42 17H22Z" fill="url(#camTop)"/>
                                <!-- Main camera body -->
                                <rect x="6" y="17" width="52" height="35" rx="8" fill="url(#camBody)"/>
                                <!-- Metallic top trim -->
                                <path d="M6 23C6 19.6863 8.68629 17 12 17H52C55.3137 17 58 19.6863 58 23V24H6V23Z" fill="#D1D5DB" fill-opacity="0.25"/>
                                <!-- Flash window -->
                                <rect x="46" y="21" width="7" height="4.5" rx="1.5" fill="#FEF08A" stroke="#F59E0B" stroke-width="0.8"/>
                                <!-- Outer metallic lens ring -->
                                <circle cx="32" cy="35" r="13.5" fill="url(#lensRim)"/>
                                <!-- Inner dark barrel -->
                                <circle cx="32" cy="35" r="11" fill="#111827"/>
                                <!-- Glass optical element -->
                                <circle cx="32" cy="35" r="8.8" fill="url(#camLens)"/>
                                <!-- Aperture inner ring -->
                                <circle cx="32" cy="35" r="4.5" fill="#090D16" stroke="#60A5FA" stroke-width="0.8" stroke-opacity="0.6"/>
                                <!-- Glass specular reflections -->
                                <ellipse cx="28.5" cy="31" rx="2.6" ry="1.6" transform="rotate(-30 28.5 31)" fill="#FFFFFF" fill-opacity="0.85"/>
                                <circle cx="35.5" cy="38.5" r="1.1" fill="#BAE6FD" fill-opacity="0.75"/>
                            </svg>
                        </button>

                        <button type="button" id="galleryIconBtn" class="pic-icon-btn" aria-label="Gallery" title="Gallery">
                            <svg width="48" height="48" viewBox="0 0 64 64" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <defs>
                                    <linearGradient id="galBack" x1="12" y1="8" x2="54" y2="48" gradientUnits="userSpaceOnUse">
                                        <stop offset="0%" stop-color="#F472B6"/>
                                        <stop offset="100%" stop-color="#8B5CF6"/>
                                    </linearGradient>
                                    <linearGradient id="galSky" x1="8" y1="14" x2="48" y2="46" gradientUnits="userSpaceOnUse">
                                        <stop offset="0%" stop-color="#38BDF8"/>
                                        <stop offset="60%" stop-color="#60A5FA"/>
                                        <stop offset="100%" stop-color="#93C5FD"/>
                                    </linearGradient>
                                    <linearGradient id="galMtn1" x1="12" y1="30" x2="34" y2="50" gradientUnits="userSpaceOnUse">
                                        <stop offset="0%" stop-color="#10B981"/>
                                        <stop offset="100%" stop-color="#047857"/>
                                    </linearGradient>
                                    <linearGradient id="galMtn2" x1="26" y1="34" x2="48" y2="50" gradientUnits="userSpaceOnUse">
                                        <stop offset="0%" stop-color="#34D399"/>
                                        <stop offset="100%" stop-color="#059669"/>
                                    </linearGradient>
                                </defs>
                                <!-- Back tilted photo card -->
                                <g transform="rotate(8 36 30)">
                                    <rect x="14" y="10" width="40" height="36" rx="7" fill="#FFFFFF" stroke="#E5E7EB" stroke-width="1"/>
                                    <rect x="17" y="13" width="34" height="26" rx="4.5" fill="url(#galBack)"/>
                                </g>
                                <!-- Front polaroid/photo frame -->
                                <rect x="8" y="14" width="42" height="38" rx="8" fill="#FFFFFF" stroke="#E5E7EB" stroke-width="1"/>
                                <!-- Sky viewport -->
                                <rect x="11.5" y="17.5" width="35" height="27" rx="5" fill="url(#galSky)"/>
                                <!-- Warm glowing sun -->
                                <circle cx="38" cy="24.5" r="4" fill="#FDE047"/>
                                <circle cx="38" cy="24.5" r="5.5" fill="#FEF08A" fill-opacity="0.35"/>
                                <!-- Back mountain peak -->
                                <path d="M24 44.5L35 30.5L46.5 44.5H24Z" fill="url(#galMtn2)"/>
                                <!-- Front mountain peak -->
                                <path d="M11.5 44.5L23.5 28.5L36.5 44.5H11.5Z" fill="url(#galMtn1)"/>
                            </svg>
                        </button>
                    </div>

                    <div id="photoStatusMsg" class="small text-muted mb-2">
                        Tap the camera icon to request permission or the gallery icon to choose a photo.
                    </div>

                    <!-- Hidden Gallery File Picker -->
                    <input type="file" id="galleryInput" accept="image/jpeg,image/png,image/webp" class="d-none">

                    <!-- Camera Preview & Capture Box (opens only after Camera icon & permission) -->
                    <div id="cameraPanel" class="d-none mt-2">
                        <video id="video" width="100%" height="160" autoplay playsinline class="border rounded bg-dark mb-2" style="object-fit: cover;"></video>
                        <canvas id="canvas" width="320" height="240" style="display:none;"></canvas>
                        <div class="d-flex justify-content-center gap-2 mb-2">
                            <button type="button" id="snap" class="btn btn-dark btn-sm px-3">
                                <i class="fa-solid fa-camera me-1"></i> Capture Photo
                            </button>
                            <button type="button" id="closeCameraBtn" class="btn btn-outline-secondary btn-sm px-3">
                                Close
                            </button>
                        </div>
                    </div>

                    <!-- Selected / Captured Photo Preview -->
                    <div id="snapshot-preview" class="mt-2">
                        <img id="preview-img" src="" alt="Preview" class="rounded-circle border shadow-sm" style="width: 76px; height: 76px; object-fit: cover; display: none;" />
                    </div>
                </div>
                <!-- Hidden input holding Base64 photo -->
                <input type="hidden" name="profile_pic_base64" id="profile_pic_base64" required>
            </div>

            <button type="submit" class="btn btn-gold mb-3">
                <?= $is_admin_session ? 'Register Visitor' : 'Create account' ?>
            </button>
        </form>
        
        <div class="text-center mt-3 pt-3 border-top">
            <?php if ($is_admin_session): ?>
                <span class="text-muted small">Done registering?</span>
                <a href="index.php" class="link-green small ms-1"><i class="fa-solid fa-arrow-left me-1"></i>Back to Dashboard</a>
            <?php else: ?>
                <span class="text-muted small">Already have an account?</span>
                <a href="visitor_login.php" class="link-green small ms-1">Log in as a visitor</a>
            <?php endif; ?>
        </div>

    <?php else: ?>
        <div class="text-center">
            <h3 class="text-success fw-bold mb-1">Account Created Successfully!</h3>
            <p class="text-muted small mb-2">Your official VSU visitor account, profile photo, and QR pass have been generated.</p>
            <?php if (!empty($email_notice)): ?>
                <div class="alert alert-info py-2 px-3 small mb-4">
                    <i class="fa-solid fa-envelope me-1"></i> <?= htmlspecialchars($email_notice) ?>
                </div>
            <?php endif; ?>
            
            <div class="border p-3 p-sm-4 rounded bg-light mb-4 text-start">
                <div class="d-flex flex-column flex-sm-row justify-content-between align-items-center gap-3 border-bottom pb-3 mb-3">
                    <div class="d-flex align-items-center text-center text-sm-start flex-column flex-sm-row">
                        <?php if (!empty($new_visitor['profile_pic'])): ?>
                            <img src="<?= htmlspecialchars($new_visitor['profile_pic']) ?>" class="rounded-circle border me-sm-3 mb-2 mb-sm-0" width="60" height="60" style="object-fit: cover;">
                        <?php else: ?>
                            <div class="rounded-circle border me-sm-3 mb-2 mb-sm-0 d-flex align-items-center justify-content-center bg-white text-success fw-bold" style="width: 60px; height: 60px; font-size: 1.4rem;">
                                <?= strtoupper(substr($new_visitor['full_name'], 0, 1)) ?>
                            </div>
                        <?php endif; ?>
                        <div>
                            <span class="badge bg-success mb-1">Active Pass</span>
                            <h4 class="fw-bold mb-0 text-dark fs-5"><?= htmlspecialchars($new_visitor['full_name']) ?></h4>
                        </div>
                    </div>
                    <div id="qrcode"></div>
                </div>
                <p class="mb-1 small"><strong>Visitor ID:</strong> <span class="text-primary font-monospace"><?= htmlspecialchars($new_visitor['visitor_id']) ?></span></p>
                <p class="mb-1 small"><strong>Email:</strong> <?= htmlspecialchars($new_visitor['email']) ?></p>
                <p class="mb-1 small"><strong>Office Visited:</strong> <?= htmlspecialchars($new_visitor['office']) ?></p>
                <p class="mb-1 small"><strong>Purpose:</strong> <?= htmlspecialchars($new_visitor['purpose']) ?></p>
            </div>

            <div class="d-flex flex-column flex-sm-row gap-2">
                <button type="button" onclick="window.print()" class="btn btn-outline-secondary w-100 w-sm-50">
                    <i class="fa-solid fa-print me-1"></i> Print Pass
                </button>
                <?php if ($is_admin_session): ?>
                    <a href="index.php" class="btn btn-gold w-100 w-sm-50 text-decoration-none d-flex align-items-center justify-content-center">
                        Back to Dashboard
                    </a>
                <?php else: ?>
                    <a href="visitor_login.php" class="btn btn-gold w-100 w-sm-50 text-decoration-none d-flex align-items-center justify-content-center">
                        Log in now
                    </a>
                <?php endif; ?>
            </div>

            <?php if ($is_admin_session): ?>
                <div class="mt-3">
                    <a href="register.php" class="link-green small"><i class="fa-solid fa-user-plus me-1"></i> Register Another Visitor</a>
                </div>
            <?php endif; ?>
        </div>

        <script>
            // Render QR code using generated Visitor ID
            new QRCode(document.getElementById("qrcode"), {
                text: "<?= htmlspecialchars($new_visitor['visitor_id'], ENT_QUOTES, 'UTF-8') ?>",
                width: 100,
                height: 100
            });
        </script>
    <?php endif; ?>
</div>

<script>
// Camera permission, gallery selection, and form validation logic
const cameraIconBtn = document.getElementById('cameraIconBtn');
const galleryIconBtn = document.getElementById('galleryIconBtn');
const galleryInput = document.getElementById('galleryInput');
const cameraPanel = document.getElementById('cameraPanel');
const closeCameraBtn = document.getElementById('closeCameraBtn');
const photoStatusMsg = document.getElementById('photoStatusMsg');

const video = document.getElementById('video');
const canvas = document.getElementById('canvas');
const snapButton = document.getElementById('snap');
const previewImg = document.getElementById('preview-img');
const base64Input = document.getElementById('profile_pic_base64');
const registrationForm = document.getElementById('registrationForm');
const contactInput = document.getElementById('contact_no');
const passwordInput = document.getElementById('passwordInput');
const confirmPasswordInput = document.getElementById('confirmPasswordInput');

let mediaStream = null;

function stopCamera() {
    if (mediaStream) {
        mediaStream.getTracks().forEach(track => track.stop());
        mediaStream = null;
    }
    if (video) {
        video.srcObject = null;
    }
    if (cameraPanel) {
        cameraPanel.classList.add('d-none');
    }
}

function applyProfilePhoto(dataUrl, label) {
    base64Input.value = dataUrl;
    previewImg.src = dataUrl;
    previewImg.style.display = 'inline-block';
    if (photoStatusMsg) {
        photoStatusMsg.innerHTML = '<span class="text-success fw-semibold"><i class="fa-solid fa-check me-1"></i>Photo selected from ' + label + '.</span>';
    }
}

// Allow only digits and up to 11 characters in contact number
if (contactInput) {
    contactInput.addEventListener('input', function() {
        this.value = this.value.replace(/\D/g, '').slice(0, 11);
        if (/^[0-9]{11}$/.test(this.value)) {
            this.classList.remove('is-invalid');
        }
    });
}

// Request camera permission only when Camera icon is clicked
if (cameraIconBtn && video) {
    cameraIconBtn.addEventListener('click', async function() {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            alert("Camera access is not supported in this browser or requires HTTPS.");
            return;
        }

        const grantedPrompt = confirm("Request permission to access your camera for the visitor profile photo?");
        if (!grantedPrompt) {
            if (photoStatusMsg) {
                photoStatusMsg.innerHTML = '<span class="text-warning fw-semibold">Camera permission not granted. You can choose from Gallery instead.</span>';
            }
            return;
        }

        stopCamera();

        try {
            if (photoStatusMsg) {
                photoStatusMsg.textContent = "Requesting camera permission...";
            }
            mediaStream = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: 'user' },
                audio: false
            });
            video.srcObject = mediaStream;
            cameraPanel.classList.remove('d-none');
            if (photoStatusMsg) {
                photoStatusMsg.textContent = "Camera active. Click Capture Photo to take the picture.";
            }
        } catch (err) {
            cameraPanel.classList.add('d-none');
            if (photoStatusMsg) {
                photoStatusMsg.innerHTML = '<span class="text-danger fw-semibold">Camera permission denied or unavailable. Try Gallery instead.</span>';
            }
            alert("Camera permission was denied or no camera was detected. You can use the Gallery icon instead.");
        }
    });
}

if (closeCameraBtn) {
    closeCameraBtn.addEventListener('click', function() {
        stopCamera();
        if (photoStatusMsg && !base64Input.value) {
            photoStatusMsg.innerHTML = 'Tap the camera icon to request permission or the gallery icon to choose a photo.';
        }
    });
}

if (snapButton && video && canvas) {
    snapButton.addEventListener('click', function() {
        if (!mediaStream) {
            alert("Please click the Camera icon first.");
            return;
        }
        const context = canvas.getContext('2d');
        context.drawImage(video, 0, 0, canvas.width, canvas.height);
        const dataURL = canvas.toDataURL('image/png');
        applyProfilePhoto(dataURL, 'Camera');
        stopCamera();
        alert("Photo captured successfully!");
    });
}

// Gallery icon opens image file selector
if (galleryIconBtn && galleryInput) {
    galleryIconBtn.addEventListener('click', function() {
        galleryInput.click();
    });

    galleryInput.addEventListener('change', function() {
        const file = this.files && this.files[0];
        if (!file) return;

        const validTypes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!validTypes.includes(file.type)) {
            alert("Please choose a JPG, PNG, or WEBP image file.");
            this.value = '';
            return;
        }

        if (file.size > 3 * 1024 * 1024) {
            alert("Image must be 3MB or smaller.");
            this.value = '';
            return;
        }

        const reader = new FileReader();
        reader.onload = function(event) {
            if (event.target && typeof event.target.result === 'string') {
                applyProfilePhoto(event.target.result, 'Gallery');
                stopCamera();
            }
        };
        reader.readAsDataURL(file);
    });
}

if (registrationForm) {
    // Block submission if required fields are empty, phone != 11 digits, or password isn't alphanumeric
    registrationForm.addEventListener('submit', function(e) {
        let isValid = true;
        let customAlertMessage = '';

        const requiredFields = registrationForm.querySelectorAll('[required]:not([type="hidden"])');
        requiredFields.forEach(field => {
            if (!field.value.trim()) {
                field.classList.add('is-invalid');
                isValid = false;
            } else {
                field.classList.remove('is-invalid');
            }
        });

        if (!isValid) {
            customAlertMessage = "Please fill in all required fields marked with an asterisk (*).";
        }

        // Validate 11-digit contact number
        const phoneValue = contactInput ? contactInput.value.trim() : '';
        const isPhoneValid = /^[0-9]{11}$/.test(phoneValue);
        if (contactInput && phoneValue !== '' && !isPhoneValid) {
            contactInput.classList.add('is-invalid');
            isValid = false;
            if (!customAlertMessage) {
                customAlertMessage = "Contact number must be strictly 11 digits.";
            }
        }

        // Validate alphanumeric password (min 8 chars, letters + numbers)
        const passValue = passwordInput ? passwordInput.value : '';
        const confirmValue = confirmPasswordInput ? confirmPasswordInput.value : '';
        const isAlphanumeric = /^(?=.*[A-Za-z])(?=.*[0-9])[A-Za-z0-9]{8,}$/.test(passValue);

        if (passwordInput && passValue !== '' && !isAlphanumeric) {
            passwordInput.classList.add('is-invalid');
            isValid = false;
            if (!customAlertMessage) {
                customAlertMessage = "Password must be at least 8 alphanumeric characters with both letters and numbers.";
            }
        }

        if (confirmPasswordInput && confirmValue !== '' && passValue !== confirmValue) {
            confirmPasswordInput.classList.add('is-invalid');
            isValid = false;
            if (!customAlertMessage) {
                customAlertMessage = "Password and confirm password do not match!";
            }
        }

        if (!isValid) {
            e.preventDefault();
            alert(customAlertMessage || "Please check your inputs and try again.");
            return;
        }

        // Require photo from Camera or Gallery before submitting
        if (!base64Input.value) {
            e.preventDefault();
            alert("Please click the Camera or Gallery icon to add a profile picture before submitting.");
        }
    });
}
</script>
</body>
</html>
