<?php
require_once '../config/database.php';

// Verificar autenticación
if (!isset($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

$user_id = $_SESSION['user_id'];

// Obtener citas del usuario
try {
    $stmt = $pdo->prepare("
        SELECT a.*, 
               u1.first_name as professional_first_name, 
               u1.last_name as professional_last_name,
               u1.email as professional_email,
               u2.first_name as user_first_name,
               u2.last_name as user_last_name,
               c.case_number,
               c.title as case_title,
               p.profession_type,
               p.specialization
        FROM appointments a
        JOIN professionals p ON a.professional_id = p.id
        JOIN users u1 ON p.user_id = u1.id
        JOIN users u2 ON a.user_id = u2.id
        LEFT JOIN cases c ON a.case_id = c.id
        WHERE a.user_id = ? OR p.user_id = ?
        ORDER BY a.appointment_date DESC, a.start_time DESC
    ");
    $stmt->execute([$user_id, $user_id]);
    $appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $appointments = [];
}

// Obtener profesionales disponibles para programar citas
try {
    $stmt = $pdo->query("
        SELECT p.*, u.first_name, u.last_name, u.email, u.phone, p.profession_type, p.specialization
        FROM professionals p
        JOIN users u ON p.user_id = u.id
        WHERE p.is_verified = 1 AND u.status = 'activo'
        ORDER BY u.first_name, u.last_name
    ");
    $professionals = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $professionals = [];
}

// Obtener casos del usuario
try {
    $stmt = $pdo->prepare("SELECT id, case_number, title, status FROM cases WHERE user_id = ? AND status IN ('registrado', 'en_revision', 'asignado', 'en_proceso') ORDER BY created_at DESC");
    $stmt->execute([$user_id]);
    $user_cases = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $user_cases = [];
}

// Procesar solicitud de nueva cita
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'schedule_appointment') {
        $professional_id = intval($_POST['professional_id'] ?? 0);
        $case_id = intval($_POST['case_id'] ?? 0);
        $appointment_date = sanitizeInput($_POST['appointment_date'] ?? '');
        $start_time = sanitizeInput($_POST['start_time'] ?? '');
        $duration = intval($_POST['duration'] ?? 60);
        $appointment_type = sanitizeInput($_POST['appointment_type'] ?? 'virtual');
        $notes = sanitizeInput($_POST['notes'] ?? '');
        $meeting_platform = sanitizeInput($_POST['meeting_platform'] ?? 'zoom');
        
        if ($professional_id === 0 || empty($appointment_date) || empty($start_time)) {
            $error = 'Por favor complete todos los campos obligatorios.';
        } else {
            try {
                // Verificar disponibilidad del profesional
                $stmt = $pdo->prepare("
                    SELECT COUNT(*) FROM appointments 
                    WHERE professional_id = ? 
                    AND appointment_date = ? 
                    AND (
                        (start_time <= ? AND ADDTIME(start_time, SEC_TO_TIME(? * 60)) > ?)
                        OR (start_time < ADDTIME(?, SEC_TO_TIME(? * 60)) AND ADDTIME(start_time, SEC_TO_TIME(? * 60)) >= ?)
                    )
                    AND status != 'cancelada'
                ");
                $stmt->execute([$professional_id, $appointment_date, $start_time, $duration, $start_time, $start_time, $duration, $duration, $start_time]);
                $conflicts = $stmt->fetchColumn();
                
                if ($conflicts > 0) {
                    $error = 'El profesional no está disponible en ese horario. Por favor seleccione otro horario.';
                } else {
                    // Generar link de reunión virtual
                    $meeting_link = null;
                    $meeting_id = null;
                    $meeting_password = null;
                    
                    if ($appointment_type === 'virtual') {
                        $meeting_id = generateMeetingId();
                        $meeting_password = generateMeetingPassword();
                        $meeting_link = generateMeetingLink($meeting_platform, $meeting_id);
                    }
                    
                    // Crear la cita
                    $stmt = $pdo->prepare("
                        INSERT INTO appointments (user_id, professional_id, case_id, appointment_date, start_time, duration, 
                        appointment_type, meeting_platform, meeting_link, meeting_id, meeting_password, notes, status)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'programada')
                    ");
                    $stmt->execute([$user_id, $professional_id, $case_id ?: null, $appointment_date, $start_time, $duration, 
                                   $appointment_type, $meeting_platform, $meeting_link, $meeting_id, $meeting_password, $notes]);
                    
                    $appointment_id = $pdo->lastInsertId();
                    
                    // Crear notificación para el profesional
                    $stmt = $pdo->prepare("SELECT first_name, last_name FROM users WHERE id = ?");
                    $stmt->execute([$user_id]);
                    $user = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    $notification_title = 'Nueva cita programada';
                    $notification_message = 'El usuario ' . $user['first_name'] . ' ' . $user['last_name'] . ' ha programado una cita para el ' . 
                                           date('d/m/Y', strtotime($appointment_date)) . ' a las ' . $start_time;
                    
                    $stmt = $pdo->prepare("SELECT user_id FROM professionals WHERE id = ?");
                    $stmt->execute([$professional_id]);
                    $prof_user_id = $stmt->fetchColumn();
                    
                    $stmt = $pdo->prepare("INSERT INTO notifications (user_id, title, message, type, related_id, related_type) VALUES (?, ?, ?, 'cita', ?, 'appointment')");
                    $stmt->execute([$prof_user_id, $notification_title, $notification_message, $appointment_id]);
                    
                    $success = 'Cita programada exitosamente. Recibirá un recordatorio antes de la cita.';
                    
                    // Recargar la página para mostrar la nueva cita
                    header("Location: appointments.php?success=" . urlencode($success));
                    exit;
                }
            } catch (PDOException $e) {
                $error = 'Error al programar la cita. Por favor intente nuevamente.';
            }
        }
    } elseif ($_POST['action'] === 'cancel_appointment') {
        $appointment_id = intval($_POST['appointment_id'] ?? 0);
        $cancellation_reason = sanitizeInput($_POST['cancellation_reason'] ?? '');
        
        if ($appointment_id === 0) {
            $error = 'ID de cita inválido.';
        } else {
            try {
                // Verificar que la cita pertenezca al usuario o al profesional
                $stmt = $pdo->prepare("
                    SELECT a.*, u1.first_name as user_first_name, u1.last_name as user_last_name,
                           u2.first_name as prof_first_name, u2.last_name as prof_last_name
                    FROM appointments a
                    JOIN users u1 ON a.user_id = u1.id
                    JOIN professionals p ON a.professional_id = p.id
                    JOIN users u2 ON p.user_id = u2.id
                    WHERE a.id = ? AND (a.user_id = ? OR p.user_id = ?)
                ");
                $stmt->execute([$appointment_id, $user_id, $user_id]);
                $appointment = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if (!$appointment) {
                    $error = 'Cita no encontrada o sin permisos para cancelarla.';
                } else {
                    // Cancelar la cita
                    $stmt = $pdo->prepare("UPDATE appointments SET status = 'cancelada', cancellation_reason = ?, cancelled_at = NOW() WHERE id = ?");
                    $stmt->execute([$cancellation_reason, $appointment_id]);
                    
                    // Crear notificación para el otro participante
                    if ($appointment['user_id'] == $user_id) {
                        // El usuario canceló, notificar al profesional
                        $notification_user_id = $appointment['professional_user_id'];
                        $notification_message = 'El usuario ' . $appointment['user_first_name'] . ' ' . $appointment['user_last_name'] . 
                                              ' ha cancelado la cita programada para el ' . date('d/m/Y', strtotime($appointment['appointment_date'])) . 
                                              ' a las ' . $appointment['start_time'];
                    } else {
                        // El profesional canceló, notificar al usuario
                        $notification_user_id = $appointment['user_id'];
                        $notification_message = 'El profesional ' . $appointment['prof_first_name'] . ' ' . $appointment['prof_last_name'] . 
                                              ' ha cancelado la cita programada para el ' . date('d/m/Y', strtotime($appointment['appointment_date'])) . 
                                              ' a las ' . $appointment['start_time'];
                    }
                    
                    $stmt = $pdo->prepare("INSERT INTO notifications (user_id, title, message, type, related_id, related_type) VALUES (?, 'Cita cancelada', ?, 'cita', ?, 'appointment')");
                    $stmt->execute([$notification_user_id, $notification_message, $appointment_id]);
                    
                    $success = 'Cita cancelada exitosamente.';
                }
            } catch (PDOException $e) {
                $error = 'Error al cancelar la cita. Por favor intente nuevamente.';
            }
        }
    } elseif ($_POST['action'] === 'complete_appointment') {
        $appointment_id = intval($_POST['appointment_id'] ?? 0);
        $notes = sanitizeInput($_POST['completion_notes'] ?? '');
        $rating = intval($_POST['rating'] ?? 0);
        $review = sanitizeInput($_POST['review'] ?? '');
        
        if ($appointment_id === 0) {
            $error = 'ID de cita inválido.';
        } else {
            try {
                // Verificar que la cita pertenezca al usuario y esté en curso
                $stmt = $pdo->prepare("
                    SELECT a.*, p.id as professional_id
                    FROM appointments a
                    JOIN professionals p ON a.professional_id = p.id
                    WHERE a.id = ? AND a.user_id = ? AND a.status = 'en_curso'
                ");
                $stmt->execute([$appointment_id, $user_id]);
                $appointment = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if (!$appointment) {
                    $error = 'Cita no encontrada o no puede ser completada.';
                } else {
                    // Completar la cita
                    $stmt = $pdo->prepare("UPDATE appointments SET status = 'completada', completion_notes = ?, completed_at = NOW() WHERE id = ?");
                    $stmt->execute([$notes, $appointment_id]);
                    
                    // Si hay calificación y reseña, crearlas
                    if ($rating > 0) {
                        $stmt = $pdo->prepare("INSERT INTO reviews (appointment_id, professional_id, user_id, rating, review, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
                        $stmt->execute([$appointment_id, $appointment['professional_id'], $user_id, $rating, $review]);
                        
                        // Actualizar calificación promedio del profesional
                        $stmt = $pdo->prepare("UPDATE professionals SET rating = (SELECT AVG(rating) FROM reviews WHERE professional_id = ?) WHERE id = ?");
                        $stmt->execute([$appointment['professional_id'], $appointment['professional_id']]);
                    }
                    
                    $success = 'Cita marcada como completada exitosamente.';
                }
            } catch (PDOException $e) {
                $error = 'Error al completar la cita. Por favor intente nuevamente.';
            }
        }
    }
}

// Funciones auxiliares
function generateMeetingId() {
    return 'RLP' . strtoupper(bin2hex(random_bytes(6)));
}

function generateMeetingPassword() {
    return strtoupper(bin2hex(random_bytes(3)));
}

function generateMeetingLink($platform, $meeting_id) {
    switch ($platform) {
        case 'zoom':
            return 'https://zoom.us/j/' . $meeting_id;
        case 'teams':
            return 'https://teams.microsoft.com/l/meetup-join/' . $meeting_id;
        case 'google':
            return 'https://meet.google.com/' . $meeting_id;
        default:
            return 'https://zoom.us/j/' . $meeting_id;
    }
}

// Obtener mensaje de éxito de la URL si existe
if (isset($_GET['success'])) {
    $success = $_GET['success'];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Citas y Reuniones - R.L. PLUS</title>
    <link rel="stylesheet" href="../styles.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        .dashboard-container {
            display: flex;
            min-height: 100vh;
            background: #f8f9fa;
        }
        
        .sidebar {
            width: 280px;
            background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%);
            color: white;
            padding: 20px;
            position: fixed;
            height: 100vh;
            overflow-y: auto;
        }
        
        .sidebar h2 {
            color: white;
            margin-bottom: 30px;
            text-align: center;
        }
        
        .nav-menu {
            list-style: none;
            padding: 0;
        }
        
        .nav-menu li {
            margin-bottom: 10px;
        }
        
        .nav-menu a {
            color: #ecf0f1;
            text-decoration: none;
            padding: 12px 15px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            transition: all 0.3s ease;
        }
        
        .nav-menu a:hover,
        .nav-menu a.active {
            background: rgba(255,255,255,0.1);
            color: white;
        }
        
        .nav-menu i {
            margin-right: 10px;
            width: 20px;
        }
        
        .main-content {
            flex: 1;
            margin-left: 280px;
            padding: 20px;
        }
        
        .header {
            background: white;
            padding: 20px;
            border-radius: 15px;
            margin-bottom: 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .appointments-container {
            display: grid;
            grid-template-columns: 1fr;
            gap: 20px;
        }
        
        .section-card {
            background: white;
            border-radius: 15px;
            padding: 25px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        
        .section-title {
            color: #2c3e50;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        
        .appointment-card {
            background: #f8f9fa;
            border-radius: 10px;
            padding: 20px;
            margin-bottom: 15px;
            border-left: 4px solid #667eea;
            transition: all 0.3s ease;
        }
        
        .appointment-card:hover {
            transform: translateX(5px);
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        
        .appointment-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 15px;
        }
        
        .appointment-info h3 {
            color: #2c3e50;
            margin-bottom: 5px;
        }
        
        .appointment-datetime {
            color: #667eea;
            font-weight: 500;
            font-size: 1.1rem;
        }
        
        .appointment-status {
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 500;
            text-transform: uppercase;
        }
        
        .status-programada {
            background: #e3f2fd;
            color: #1976d2;
        }
        
        .status-confirmada {
            background: #e8f5e8;
            color: #388e3c;
        }
        
        .status-en_curso {
            background: #fff3e0;
            color: #f57c00;
        }
        
        .status-completada {
            background: #f3e5f5;
            color: #7b1fa2;
        }
        
        .status-cancelada {
            background: #ffebee;
            color: #d32f2f;
        }
        
        .appointment-details {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-bottom: 15px;
        }
        
        .detail-item {
            display: flex;
            align-items: center;
            gap: 10px;
            color: #555;
            font-size: 0.9rem;
        }
        
        .detail-item i {
            color: #667eea;
            width: 16px;
        }
        
        .appointment-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }
        
        .btn {
            padding: 8px 16px;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 0.9rem;
            transition: all 0.3s ease;
        }
        
        .btn-primary {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
        }
        
        .btn-secondary {
            background: #95a5a6;
            color: white;
        }
        
        .btn-success {
            background: #27ae60;
            color: white;
        }
        
        .btn-danger {
            background: #e74c3c;
            color: white;
        }
        
        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(0,0,0,0.2);
        }
        
        .schedule-form {
            background: #f8f9fa;
            border-radius: 10px;
            padding: 20px;
        }
        
        .form-group {
            margin-bottom: 20px;
        }
        
        .form-label {
            display: block;
            margin-bottom: 8px;
            font-weight: 500;
            color: #2c3e50;
        }
        
        .form-control {
            width: 100%;
            padding: 12px 15px;
            border: 2px solid #ecf0f1;
            border-radius: 8px;
            font-size: 14px;
            transition: all 0.3s ease;
        }
        
        .form-control:focus {
            outline: none;
            border-color: #667eea;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
        }
        
        .form-textarea {
            resize: vertical;
            min-height: 100px;
        }
        
        .time-slots {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(100px, 1fr));
            gap: 10px;
            margin-top: 10px;
        }
        
        .time-slot {
            padding: 10px;
            border: 2px solid #ecf0f1;
            border-radius: 6px;
            text-align: center;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        
        .time-slot:hover {
            border-color: #667eea;
            background: #f8f9fa;
        }
        
        .time-slot.selected {
            border-color: #667eea;
            background: #667eea;
            color: white;
        }
        
        .time-slot.disabled {
            opacity: 0.5;
            cursor: not-allowed;
            background: #ecf0f1;
        }
        
        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0,0,0,0.5);
        }
        
        .modal-content {
            background-color: white;
            margin: 5% auto;
            padding: 30px;
            border-radius: 15px;
            width: 90%;
            max-width: 600px;
            max-height: 80vh;
            overflow-y: auto;
        }
        
        .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            padding-bottom: 15px;
            border-bottom: 2px solid #ecf0f1;
        }
        
        .close {
            color: #aaa;
            font-size: 28px;
            font-weight: bold;
            cursor: pointer;
        }
        
        .close:hover {
            color: #000;
        }
        
        .alert {
            padding: 15px;
            border-radius: 10px;
            margin-bottom: 20px;
            font-size: 14px;
        }
        
        .alert-error {
            background: #fee;
            color: #c33;
            border: 1px solid #fcc;
        }
        
        .alert-success {
            background: #efe;
            color: #3c3;
            border: 1px solid #cfc;
        }
        
        .meeting-info {
            background: #f8f9fa;
            border-radius: 8px;
            padding: 15px;
            margin-top: 15px;
        }
        
        .meeting-link {
            background: #667eea;
            color: white;
            padding: 10px 15px;
            border-radius: 6px;
            text-decoration: none;
            display: inline-block;
            margin-top: 10px;
        }
        
        .meeting-link:hover {
            background: #5a6fd8;
        }
        
        @media (max-width: 768px) {
            .sidebar {
                width: 100%;
                height: auto;
                position: relative;
            }
            
            .main-content {
                margin-left: 0;
            }
            
            .appointment-header {
                flex-direction: column;
                gap: 10px;
            }
            
            .appointment-actions {
                justify-content: center;
            }
        }
    </style>
</head>
<body>
    <div class="dashboard-container">
        <!-- Sidebar -->
        <div class="sidebar">
            <h2><i class="fas fa-balance-scale"></i> R.L. PLUS</h2>
            <ul class="nav-menu">
                <li><a href="dashboard.php"><i class="fas fa-tachometer-alt"></i> Dashboard</a></li>
                <li><a href="cases.php"><i class="fas fa-folder-open"></i> Mis Casos</a></li>
                <li><a href="services.php"><i class="fas fa-user-md"></i> Servicios</a></li>
                <li><a href="appointments.php" class="active"><i class="fas fa-calendar-alt"></i> Citas</a></li>
                <li><a href="professionals.php"><i class="fas fa-users"></i> Profesionales</a></li>
                <li><a href="messages.php"><i class="fas fa-envelope"></i> Mensajes</a></li>
                <li><a href="documents.php"><i class="fas fa-file-alt"></i> Documentos</a></li>
                <li><a href="payments.php"><i class="fas fa-credit-card"></i> Pagos</a></li>
                <li><a href="profile.php"><i class="fas fa-user"></i> Perfil</a></li>
                <li><a href="../logout.php"><i class="fas fa-sign-out-alt"></i> Cerrar Sesión</a></li>
            </ul>
        </div>
        
        <!-- Main Content -->
        <div class="main-content">
            <!-- Header -->
            <div class="header">
                <div>
                    <h1>Citas y Reuniones Virtuales</h1>
                    <p style="color: #7f8c8d; margin-top: 5px;">Gestiona tus citas con profesionales expertos</p>
                </div>
                <button class="btn btn-primary" onclick="openScheduleModal()">
                    <i class="fas fa-calendar-plus"></i> Programar Nueva Cita
                </button>
            </div>
            
            <!-- Alerts -->
            <?php if (isset($error)): ?>
                <div class="alert alert-error">
                    <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($error); ?>
                </div>
            <?php endif; ?>
            
            <?php if (isset($success)): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($success); ?>
                </div>
            <?php endif; ?>
            
            <!-- Appointments Container -->
            <div class="appointments-container">
                <!-- Upcoming Appointments -->
                <div class="section-card">
                    <h2 class="section-title">
                        <i class="fas fa-calendar-alt"></i>
                        Próximas Citas
                    </h2>
                    
                    <?php
                    $upcoming_appointments = array_filter($appointments, function($appointment) {
                        return in_array($appointment['status'], ['programada', 'confirmada']) && 
                               strtotime($appointment['appointment_date'] . ' ' . $appointment['start_time']) >= time();
                    });
                    
                    if (empty($upcoming_appointments)): ?>
                        <div style="text-align: center; padding: 40px; color: #7f8c8d;">
                            <i class="fas fa-calendar-times" style="font-size: 3rem; margin-bottom: 15px; color: #bdc3c7;"></i>
                            <h3>No tienes citas programadas</h3>
                            <p>Programa una nueva cita con uno de nuestros profesionales expertos.</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($upcoming_appointments as $appointment): ?>
                            <div class="appointment-card">
                                <div class="appointment-header">
                                    <div class="appointment-info">
                                        <h3><?php echo htmlspecialchars($appointment['user_id'] == $user_id ? 
                                            'Cita con ' . $appointment['professional_first_name'] . ' ' . $appointment['professional_last_name'] :
                                            'Cita con ' . $appointment['user_first_name'] . ' ' . $appointment['user_last_name']); ?></h3>
                                        <div class="appointment-datetime">
                                            <i class="fas fa-calendar"></i>
                                            <?php echo date('d/m/Y', strtotime($appointment['appointment_date'])); ?>
                                            <i class="fas fa-clock" style="margin-left: 15px;"></i>
                                            <?php echo $appointment['start_time']; ?>
                                            (<?php echo $appointment['duration']; ?> min)
                                        </div>
                                    </div>
                                    <span class="appointment-status status-<?php echo $appointment['status']; ?>">
                                        <?php echo ucfirst(str_replace('_', ' ', $appointment['status'])); ?>
                                    </span>
                                </div>
                                
                                <div class="appointment-details">
                                    <div class="detail-item">
                                        <i class="fas fa-user-md"></i>
                                        Profesional: <?php echo htmlspecialchars($appointment['professional_first_name'] . ' ' . $appointment['professional_last_name']); ?>
                                    </div>
                                    <div class="detail-item">
                                        <i class="fas fa-briefcase"></i>
                                        <?php echo ucfirst($appointment['profession_type']); ?> - <?php echo htmlspecialchars($appointment['specialization']); ?>
                                    </div>
                                    <div class="detail-item">
                                        <i class="fas fa-laptop"></i>
                                        <?php echo ucfirst($appointment['appointment_type']); ?>
                                        <?php echo $appointment['appointment_type'] === 'virtual' ? '(' . ucfirst($appointment['meeting_platform']) . ')' : ''; ?>
                                    </div>
                                    <?php if ($appointment['case_title']): ?>
                                        <div class="detail-item">
                                            <i class="fas fa-folder-open"></i>
                                            Caso: <?php echo htmlspecialchars($appointment['case_number'] . ' - ' . $appointment['case_title']); ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                
                                <?php if ($appointment['appointment_type'] === 'virtual' && $appointment['meeting_link'] && in_array($appointment['status'], ['confirmada', 'en_curso'])): ?>
                                    <div class="meeting-info">
                                        <strong>Información de la reunión virtual:</strong>
                                        <div style="margin-top: 10px;">
                                            <div><strong>ID de reunión:</strong> <?php echo htmlspecialchars($appointment['meeting_id']); ?></div>
                                            <?php if ($appointment['meeting_password']): ?>
                                                <div><strong>Contraseña:</strong> <?php echo htmlspecialchars($appointment['meeting_password']); ?></div>
                                            <?php endif; ?>
                                            <a href="<?php echo htmlspecialchars($appointment['meeting_link']); ?>" target="_blank" class="meeting-link">
                                                <i class="fas fa-video"></i> Unirse a la reunión
                                            </a>
                                        </div>
                                    </div>
                                <?php endif; ?>
                                
                                <div class="appointment-actions">
                                    <?php if ($appointment['status'] === 'programada'): ?>
                                        <?php if ($appointment['user_id'] == $user_id): ?>
                                            <button class="btn btn-danger" onclick="cancelAppointment(<?php echo $appointment['id']; ?>, '<?php echo htmlspecialchars($appointment['user_first_name'] . ' ' . $appointment['user_last_name']); ?>')">
                                                <i class="fas fa-times"></i> Cancelar
                                            </button>
                                        <?php endif; ?>
                                        <button class="btn btn-success" onclick="confirmAppointment(<?php echo $appointment['id']; ?>)">
                                            <i class="fas fa-check"></i> Confirmar
                                        </button>
                                    <?php elseif ($appointment['status'] === 'confirmada'): ?>
                                        <button class="btn btn-primary" onclick="startAppointment(<?php echo $appointment['id']; ?>)">
                                            <i class="fas fa-play"></i> Iniciar Cita
                                        </button>
                                        <?php if ($appointment['user_id'] == $user_id): ?>
                                            <button class="btn btn-danger" onclick="cancelAppointment(<?php echo $appointment['id']; ?>, '<?php echo htmlspecialchars($appointment['user_first_name'] . ' ' . $appointment['user_last_name']); ?>')">
                                                <i class="fas fa-times"></i> Cancelar
                                            </button>
                                        <?php endif; ?>
                                    <?php elseif ($appointment['status'] === 'en_curso'): ?>
                                        <button class="btn btn-success" onclick="completeAppointment(<?php echo $appointment['id']; ?>)">
                                            <i class="fas fa-check-circle"></i> Completar Cita
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                
                <!-- Past Appointments -->
                <div class="section-card">
                    <h2 class="section-title">
                        <i class="fas fa-history"></i>
                        Citas Anteriores
                    </h2>
                    
                    <?php
                    $past_appointments = array_filter($appointments, function($appointment) {
                        return in_array($appointment['status'], ['completada', 'cancelada']) || 
                               strtotime($appointment['appointment_date'] . ' ' . $appointment['start_time']) < time();
                    });
                    
                    if (empty($past_appointments)): ?>
                        <div style="text-align: center; padding: 40px; color: #7f8c8d;">
                            <i class="fas fa-history" style="font-size: 3rem; margin-bottom: 15px; color: #bdc3c7;"></i>
                            <h3>No tienes citas anteriores</h3>
                            <p>Las citas completadas o canceladas aparecerán aquí.</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($past_appointments as $appointment): ?>
                            <div class="appointment-card" style="border-left-color: #<?php echo $appointment['status'] === 'completada' ? '27ae60' : 'e74c3c'; ?>;">
                                <div class="appointment-header">
                                    <div class="appointment-info">
                                        <h3><?php echo htmlspecialchars($appointment['user_id'] == $user_id ? 
                                            'Cita con ' . $appointment['professional_first_name'] . ' ' . $appointment['professional_last_name'] :
                                            'Cita con ' . $appointment['user_first_name'] . ' ' . $appointment['user_last_name']); ?></h3>
                                        <div class="appointment-datetime">
                                            <i class="fas fa-calendar"></i>
                                            <?php echo date('d/m/Y', strtotime($appointment['appointment_date'])); ?>
                                            <i class="fas fa-clock" style="margin-left: 15px;"></i>
                                            <?php echo $appointment['start_time']; ?>
                                        </div>
                                    </div>
                                    <span class="appointment-status status-<?php echo $appointment['status']; ?>">
                                        <?php echo ucfirst(str_replace('_', ' ', $appointment['status'])); ?>
                                    </span>
                                </div>
                                
                                <div class="appointment-details">
                                    <div class="detail-item">
                                        <i class="fas fa-user-md"></i>
                                        Profesional: <?php echo htmlspecialchars($appointment['professional_first_name'] . ' ' . $appointment['professional_last_name']); ?>
                                    </div>
                                    <div class="detail-item">
                                        <i class="fas fa-briefcase"></i>
                                        <?php echo ucfirst($appointment['profession_type']); ?>
                                    </div>
                                    <?php if ($appointment['cancellation_reason']): ?>
                                        <div class="detail-item">
                                            <i class="fas fa-exclamation-triangle"></i>
                                            Razón: <?php echo htmlspecialchars($appointment['cancellation_reason']); ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($appointment['completion_notes']): ?>
                                        <div class="detail-item">
                                            <i class="fas fa-sticky-note"></i>
                                            Notas: <?php echo htmlspecialchars($appointment['completion_notes']); ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Schedule Appointment Modal -->
    <div id="scheduleModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Programar Nueva Cita</h2>
                <span class="close" onclick="closeScheduleModal()">&times;</span>
            </div>
            
            <form method="POST" id="scheduleForm">
                <input type="hidden" name="action" value="schedule_appointment">
                
                <div class="form-group">
                    <label class="form-label">Profesional *</label>
                    <select name="professional_id" class="form-control" required onchange="loadAvailableSlots()">
                        <option value="">Seleccione un profesional</option>
                        <?php foreach ($professionals as $professional): ?>
                            <option value="<?php echo $professional['id']; ?>">
                                <?php echo htmlspecialchars($professional['first_name'] . ' ' . $professional['last_name'] . ' - ' . ucfirst($professional['profession_type'])); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Caso Relacionado</label>
                    <select name="case_id" class="form-control">
                        <option value="">Seleccione un caso (opcional)</option>
                        <?php foreach ($user_cases as $case): ?>
                            <option value="<?php echo $case['id']; ?>">
                                <?php echo htmlspecialchars($case['case_number'] . ' - ' . $case['title']); ?>
                                (<?php echo ucfirst(str_replace('_', ' ', $case['status'])); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Fecha *</label>
                    <input type="date" name="appointment_date" class="form-control" required 
                           min="<?php echo date('Y-m-d'); ?>" onchange="loadAvailableSlots()">
                </div>
                
                <div class="form-group">
                    <label class="form-label">Hora *</label>
                    <input type="time" name="start_time" class="form-control" required>
                    <small style="color: #7f8c8d;">Horario: 8:00 AM - 6:00 PM</small>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Duración (minutos) *</label>
                    <select name="duration" class="form-control" required>
                        <option value="30">30 minutos</option>
                        <option value="60" selected>1 hora</option>
                        <option value="90">1.5 horas</option>
                        <option value="120">2 horas</option>
                    </select>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Tipo de Cita *</label>
                    <select name="appointment_type" class="form-control" required onchange="toggleMeetingPlatform()">
                        <option value="virtual" selected>Virtual</option>
                        <option value="presencial">Presencial</option>
                        <option value="telefonica">Telefónica</option>
                    </select>
                </div>
                
                <div class="form-group" id="meetingPlatformGroup">
                    <label class="form-label">Plataforma de Reunión</label>
                    <select name="meeting_platform" class="form-control">
                        <option value="zoom" selected>Zoom</option>
                        <option value="teams">Microsoft Teams</option>
                        <option value="google">Google Meet</option>
                    </select>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Notas Adicionales</label>
                    <textarea name="notes" class="form-control form-textarea" 
                              placeholder="Describa brevemente el motivo de la cita o cualquier información relevante..."></textarea>
                </div>
                
                <div style="display: flex; gap: 15px; justify-content: flex-end;">
                    <button type="button" class="btn btn-secondary" onclick="closeScheduleModal()">
                        <i class="fas fa-times"></i> Cancelar
                    </button>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-calendar-plus"></i> Programar Cita
                    </button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Cancel Appointment Modal -->
    <div id="cancelModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Cancelar Cita</h2>
                <span class="close" onclick="closeCancelModal()">&times;</span>
            </div>
            
            <form method="POST" id="cancelForm">
                <input type="hidden" name="action" value="cancel_appointment">
                <input type="hidden" name="appointment_id" id="cancel_appointment_id">
                
                <div class="form-group">
                    <label class="form-label">Razón de Cancelación *</label>
                    <textarea name="cancellation_reason" class="form-control form-textarea" required 
                              placeholder="Por favor explique la razón por la cual necesita cancelar esta cita..."></textarea>
                </div>
                
                <div style="display: flex; gap: 15px; justify-content: flex-end;">
                    <button type="button" class="btn btn-secondary" onclick="closeCancelModal()">
                        <i class="fas fa-times"></i> No Cancelar
                    </button>
                    <button type="submit" class="btn btn-danger">
                        <i class="fas fa-calendar-times"></i> Sí, Cancelar Cita
                    </button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Complete Appointment Modal -->
    <div id="completeModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Completar Cita</h2>
                <span class="close" onclick="closeCompleteModal()">&times;</span>
            </div>
            
            <form method="POST" id="completeForm">
                <input type="hidden" name="action" value="complete_appointment">
                <input type="hidden" name="appointment_id" id="complete_appointment_id">
                
                <div class="form-group">
                    <label class="form-label">Notas de Finalización</label>
                    <textarea name="completion_notes" class="form-control form-textarea" 
                              placeholder="Describa brevemente los resultados de la cita o cualquier información relevante..."></textarea>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Calificación del Servicio</label>
                    <div style="margin-bottom: 10px;">
                        <?php for ($i = 1; $i <= 5; $i++): ?>
                            <span class="star" data-rating="<?php echo $i; ?>" onclick="setRating(<?php echo $i; ?>)">
                                <i class="far fa-star"></i>
                            </span>
                        <?php endfor; ?>
                    </div>
                    <input type="hidden" name="rating" id="rating" value="0">
                </div>
                
                <div class="form-group">
                    <label class="form-label">Reseña (opcional)</label>
                    <textarea name="review" class="form-control form-textarea" 
                              placeholder="Comparta su experiencia con este profesional..."></textarea>
                </div>
                
                <div style="display: flex; gap: 15px; justify-content: flex-end;">
                    <button type="button" class="btn btn-secondary" onclick="closeCompleteModal()">
                        <i class="fas fa-times"></i> Cancelar
                    </button>
                    <button type="submit" class="btn btn-success">
                        <i class="fas fa-check-circle"></i> Completar Cita
                    </button>
                </div>
            </form>
        </div>
    </div>
    
    <script>
        let currentRating = 0;
        
        function openScheduleModal() {
            document.getElementById('scheduleModal').style.display = 'block';
        }
        
        function closeScheduleModal() {
            document.getElementById('scheduleModal').style.display = 'none';
        }
        
        function openCancelModal(appointmentId, userName) {
            document.getElementById('cancel_appointment_id').value = appointmentId;
            document.getElementById('cancelModal').style.display = 'block';
        }
        
        function closeCancelModal() {
            document.getElementById('cancelModal').style.display = 'none';
        }
        
        function openCompleteModal(appointmentId) {
            document.getElementById('complete_appointment_id').value = appointmentId;
            document.getElementById('completeModal').style.display = 'block';
        }
        
        function closeCompleteModal() {
            document.getElementById('completeModal').style.display = 'none';
            currentRating = 0;
            updateStars();
        }
        
        function setRating(rating) {
            currentRating = rating;
            document.getElementById('rating').value = rating;
            updateStars();
        }
        
        function updateStars() {
            const stars = document.querySelectorAll('.star i');
            stars.forEach((star, index) => {
                if (index < currentRating) {
                    star.className = 'fas fa-star';
                } else {
                    star.className = 'far fa-star';
                }
            });
        }
        
        function toggleMeetingPlatform() {
            const appointmentType = document.querySelector('select[name="appointment_type"]').value;
            const meetingPlatformGroup = document.getElementById('meetingPlatformGroup');
            
            if (appointmentType === 'virtual') {
                meetingPlatformGroup.style.display = 'block';
            } else {
                meetingPlatformGroup.style.display = 'none';
            }
        }
        
        function loadAvailableSlots() {
            // Esta función podría cargar horarios disponibles del profesional
            // Por ahora, es una función placeholder
            console.log('Cargando horarios disponibles...');
        }
        
        function confirmAppointment(appointmentId) {
            if (confirm('¿Está seguro de que desea confirmar esta cita?')) {
                // Enviar petición AJAX para confirmar la cita
                fetch('appointments.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                    },
                    body: 'action=confirm_appointment&appointment_id=' + appointmentId
                })
                .then(response => response.text())
                .then(data => {
                    location.reload();
                })
                .catch(error => {
                    alert('Error al confirmar la cita');
                });
            }
        }
        
        function startAppointment(appointmentId) {
            if (confirm('¿Está seguro de que desea iniciar esta cita?')) {
                // Enviar petición AJAX para iniciar la cita
                fetch('appointments.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                    },
                    body: 'action=start_appointment&appointment_id=' + appointmentId
                })
                .then(response => response.text())
                .then(data => {
                    location.reload();
                })
                .catch(error => {
                    alert('Error al iniciar la cita');
                });
            }
        }
        
        // Cerrar modales al hacer clic fuera de ellos
        window.onclick = function(event) {
            const modals = document.querySelectorAll('.modal');
            modals.forEach(modal => {
                if (event.target === modal) {
                    modal.style.display = 'none';
                }
            });
        }
        
        // Auto-cerrar alertas después de 5 segundos
        setTimeout(function() {
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(function(alert) {
                alert.style.opacity = '0';
                setTimeout(function() {
                    alert.style.display = 'none';
                }, 300);
            });
        }, 5000);
    </script>
</body>
</html>