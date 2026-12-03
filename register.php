<?php
session_start();
require_once 'config.php';

$error = '';
$success = false;
$new_visitor = null;

// Preserve submitted input values in case a validation error occurs
$form_data = [
    'full_name'  => trim($_POST['full_name'] ?? ''),
    'contact_no' => trim($_POST['contact_no'] ?? ''),
    'office'     => trim($_POST['office'] ?? ''),
    'purpose'    => trim($_POST['purpose'] ?? ''),
    'address'    => trim($_POST['address'] ?? ''),
    'sex'        => trim($_POST['sex'] ?? ''),
    'email'      => trim($_POST['email'] ?? ''),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name          = $form_data['full_name'];
    $contact_no         = $form_data['contact_no'];
    $office             = $form_data['office'];
    $purpose            = $form_data['purpose'];
    $address            = $form_data['address'];
    $sex                = $form_data['sex'];
    $email              = $form_data['email'];
    $password           = $_POST['password'] ?? '';
    $c_password         = $_POST['confirm_password'] ?? '';
    $profile_pic_base64 = trim($_POST['profile_pic_base64'] ?? '');

    // 1. Server-side validation: ensure no required fields are empty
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
    // 2. Validate email address format
    elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Please enter a valid email address.";
    }
    // 3. Validate that the contact number is strictly 11 numeric digits
    elseif (!preg_match('/^[0-9]{11}$/', $contact_no)) {
        $error = "Contact number must be strictly 11 digits (e.g., 09123456789).";
    }
    // 4. Verify that password and confirm password match
    elseif ($password !== $c_password) {
        $error = "Password and confirm password do not match!";
    }
    // 5. Verify that a photo has been captured from the camera
    elseif ($profile_pic_base64 === '') {
        $error = "Please click 'Capture Photo' to take your picture before submitting.";
    } else {
        // Generate a unique Visitor ID and securely hash the password
        $visitor_id = "VSU-V-" . date('Ymd') . "-" . rand(100, 999);
        $hashed_password = password_hash($password, PASSWORD_DEFAULT);

        // Format the Base64 data URI for database storage
        if (strpos($profile_pic_base64, 'data:image/') === 0) {
            $profile_pic = $profile_pic_base64;
        } else {
            $profile_pic = 'data:image/png;base64,' . $profile_pic_base64;
        }

        // Insert the new visitor record into the database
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
        } else {
            $error = "An error occurred during registration. Please try again.";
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
    </style>
</head>
<body>

<div class="register-card">
    <div class="brand-header">
        VSU <span>VISITOR TRACK</span>
    </div>

    <?php if (!$success): ?>
        <h1 class="form-title">Create your visitor account</h1>
        <p class="form-subtitle">Enter your visitor details and snap a profile picture to generate your official VSU digital QR pass. Fields marked with <span class="text-danger fw-bold">*</span> are required.</p>

        <!-- Display error alert if server-side validation fails -->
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
                    <!-- 11-digit numeric contact number input -->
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
                    <div class="invalid-feedback small">Please enter a valid 11-digit contact number.</div>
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
                <label class="form-label">Email address <span class="text-danger">*</span></label>
                <input type="email" name="email" class="form-control" placeholder="visitor@gmail.com" value="<?= htmlspecialchars($form_data['email']) ?>" required>
                <div class="invalid-feedback small">Please enter a valid email address.</div>
            </div>

            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label">Password <span class="text-danger">*</span></label>
                    <input type="password" name="password" class="form-control" required>
                    <div class="invalid-feedback small">Please enter a password.</div>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Confirm password <span class="text-danger">*</span></label>
                    <input type="password" name="confirm_password" class="form-control" required>
                    <div class="invalid-feedback small">Please confirm your password.</div>
                </div>
            </div>

            <div class="mb-4">
                <label class="form-label fw-bold">Profile Picture (Camera Capture) <span class="text-danger">*</span></label>
                <div class="text-center border p-3 rounded bg-light">
                    <video id="video" width="100%" height="160" autoplay class="border rounded bg-dark mb-2" style="object-fit: cover;"></video>
                    <canvas id="canvas" width="320" height="240" style="display:none;"></canvas>
                    <div>
                        <button type="button" id="snap" class="btn btn-dark btn-sm px-4 mb-2"><i class="fa-solid fa-camera me-1"></i> Capture Photo</button>
                    </div>
                    <div id="snapshot-preview">
                        <img id="preview-img" src="" alt="Preview" class="rounded-circle border mt-1" style="width: 70px; height: 70px; object-fit: cover; display: none;" />
                    </div>
                </div>
                <!-- Hidden input to store the Base64 encoded snapshot -->
                <input type="hidden" name="profile_pic_base64" id="profile_pic_base64" required>
            </div>

            <button type="submit" class="btn btn-gold mb-3">
                Create account
            </button>
        </form>
        
        <div class="text-center mt-3 pt-3 border-top">
            <span class="text-muted small">Already have an account?</span> 
            <a href="visitor_login.php" class="link-green small ms-1">Log in as a visitor</a>
        </div>

    <?php else: ?>
        <div class="text-center">
            <h3 class="text-success fw-bold mb-1">Account Created Successfully!</h3>
            <p class="text-muted small mb-4">Your official VSU visitor account, profile photo, and QR pass have been generated.</p>
            
            <div class="border p-4 rounded bg-light mb-4 text-start">
                <div class="d-flex justify-content-between align-items-center border-bottom pb-3 mb-3">
                    <div class="d-flex align-items-center">
                        <?php if (!empty($new_visitor['profile_pic'])): ?>
                            <img src="<?= $new_visitor['profile_pic'] ?>" class="rounded-circle border me-3" width="60" height="60" style="object-fit: cover;">
                        <?php else: ?>
                            <div class="rounded-circle border me-3 d-flex align-items-center justify-content-center bg-white text-success fw-bold" style="width: 60px; height: 60px; font-size: 1.4rem;">
                                <?= strtoupper(substr($new_visitor['full_name'], 0, 1)) ?>
                            </div>
                        <?php endif; ?>
                        <div>
                            <span class="badge bg-success mb-1">Active Pass</span>
                            <h4 class="fw-bold mb-0 text-dark"><?= htmlspecialchars($new_visitor['full_name']) ?></h4>
                        </div>
                    </div>
                    <div id="qrcode"></div>
                </div>
                <p class="mb-1 small"><strong>Visitor ID:</strong> <span class="text-primary font-monospace"><?= $new_visitor['visitor_id'] ?></span></p>
                <p class="mb-1 small"><strong>Email:</strong> <?= htmlspecialchars($new_visitor['email']) ?></p>
                <p class="mb-1 small"><strong>Office Visited:</strong> <?= htmlspecialchars($new_visitor['office']) ?></p>
                <p class="mb-1 small"><strong>Purpose:</strong> <?= htmlspecialchars($new_visitor['purpose']) ?></p>
            </div>

            <div class="d-flex gap-2">
                <button onclick="window.print()" class="btn btn-outline-secondary w-50">
                    <i class="fa-solid fa-print me-1"></i> Print Pass
                </button>
                <a href="visitor_login.php" class="btn btn-gold w-50 text-decoration-none d-flex align-items-center justify-content-center">
                    Log in now
                </a>
            </div>
        </div>

        <script>
            // Generate QR code using the newly created Visitor ID
            new QRCode(document.getElementById("qrcode"), {
                text: "<?= $new_visitor['visitor_id'] ?>",
                width: 100,
                height: 100
            });
        </script>
    <?php endif; ?>
</div>

<script>
// Camera capture and client-side form validation script
const video = document.getElementById('video');
const canvas = document.getElementById('canvas');
const snapButton = document.getElementById('snap');
const previewImg = document.getElementById('preview-img');
const base64Input = document.getElementById('profile_pic_base64');
const registrationForm = document.getElementById('registrationForm');
const contactInput = document.getElementById('contact_no');

// Restrict contact number input to numeric digits only (max 11 characters)
if (contactInput) {
    contactInput.addEventListener('input', function() {
        this.value = this.value.replace(/\D/g, '').slice(0, 11);
        if (/^[0-9]{11}$/.test(this.value)) {
            this.classList.remove('is-invalid');
        }
    });
}

if (video && registrationForm) {
    // Request access to the user's webcam stream
    navigator.mediaDevices.getUserMedia({ video: true, audio: false })
        .then(stream => { video.srcObject = stream; })
        .catch(err => { console.log("Camera access denied or unavailable."); });

    // Capture a frame from the video stream and convert it to a Base64 PNG string
    snapButton.addEventListener('click', function() {
        const context = canvas.getContext('2d');
        context.drawImage(video, 0, 0, canvas.width, canvas.height);
        const dataURL = canvas.toDataURL('image/png');
        base64Input.value = dataURL;
        previewImg.src = dataURL;
        previewImg.style.display = 'inline-block';
        alert("Photo captured successfully!");
    });

    // Prevent form submission if any required field is empty or phone number is not 11 digits
    registrationForm.addEventListener('submit', function(e) {
        let isValid = true;

        // Check all visible required inputs, selects, and textareas
        const requiredFields = registrationForm.querySelectorAll('[required]:not([type="hidden"])');
        requiredFields.forEach(field => {
            if (!field.value.trim()) {
                field.classList.add('is-invalid');
                isValid = false;
            } else {
                field.classList.remove('is-invalid');
            }
        });

        // Validate contact number length and numeric format (strictly 11 digits)
        const phoneValue = contactInput ? contactInput.value.trim() : '';
        const isPhoneValid = /^[0-9]{11}$/.test(phoneValue);
        if (contactInput && !isPhoneValid) {
            contactInput.classList.add('is-invalid');
            isValid = false;
        }

        if (!isValid) {
            e.preventDefault();
            alert(!isPhoneValid && phoneValue !== ''
                ? "Contact number must be strictly 11 digits."
                : "Please fill in all required fields marked with an asterisk (*).");
            return;
        }

        // Ensure the user has captured a profile photo before submitting
        if (!base64Input.value) {
            e.preventDefault();
            alert("Please click 'Capture Photo' to take your profile picture using the camera before submitting.");
        }
    });
}
</script>
</body>
</html>
