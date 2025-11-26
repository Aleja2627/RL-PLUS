<?php
require_once '../config/database.php';

// Verificar autenticación
if (!isset($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

$user_id = $_SESSION['user_id'];

// Obtener información del usuario
try {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $error = 'Error al obtener información del usuario.';
}

// Obtener casos del usuario
try {
    $stmt = $pdo->prepare("SELECT c.*, ct.name as conflict_type_name, ct.category, p.first_name as prof_first_name, p.last_name as prof_last_name, prof.profession_type 
                          FROM cases c 
                          LEFT JOIN conflict_types ct ON c.conflict_type_id = ct.id 
                          LEFT JOIN professionals prof ON c.assigned_professional_id = prof.id 
                          LEFT JOIN users p ON prof.user_id = p.id 
                          WHERE c.user_id = ? ORDER BY c.created_at DESC");
    $stmt->execute([$user_id]);
    $cases = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $cases = [];
}

// Obtener citas próximas
try {
    $stmt = $pdo->prepare("SELECT a.*, p.first_name as prof_first_name, p.last_name as prof_last_name, prof.profession_type 
                          FROM appointments a 
                          LEFT JOIN professionals prof ON a.professional_id = prof.id 
                          LEFT JOIN users p ON prof.user_id = p.id 
                          WHERE a.user_id = ? AND a.scheduled_date >= NOW() ORDER BY a.scheduled_date ASC LIMIT 5");
    $stmt->execute([$user_id]);
    $upcoming_appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $upcoming_appointments = [];
}

// Obtener notificaciones no leídas
try {
    $stmt = $pdo->prepare("SELECT * FROM notifications WHERE user_id = ? AND is_read = 0 ORDER BY created_at DESC LIMIT 5");
    $stmt->execute([$user_id]);
    $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $notifications = [];
}

// Estadísticas
try {
    $stmt = $pdo->prepare("SELECT 
                          COUNT(*) as total_cases,
                          COUNT(CASE WHEN status = 'resuelto' THEN 1 END) as resolved_cases,
                          COUNT(CASE WHEN status IN ('en_proceso', 'asignado') THEN 1 END) as active_cases
                          FROM cases WHERE user_id = ?");
    $stmt->execute([$user_id]);
    $stats = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $stats = ['total_cases' => 0, 'resolved_cases' => 0, 'active_cases' => 0];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - R.L. PLUS</title>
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
        
        .user-info {
            display: flex;
            align-items: center;
        }
        
        .user-avatar {
            width: 50px;
            height: 50px;
            border-radius: 50%;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 1.2rem;
            margin-right: 15px;
        }
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }
        
        .stat-card {
            background: white;
            padding: 25px;
            border-radius: 15px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
            text-align: center;
        }
        
        .stat-number {
            font-size: 2.5rem;
            font-weight: 700;
            color: #667eea;
            margin-bottom: 10px;
        }
        
        .stat-label {
            color: #7f8c8d;
            font-size: 1rem;
        }
        
        .content-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 20px;
        }
        
        .content-card {
            background: white;
            padding: 25px;
            border-radius: 15px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        
        .card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            padding-bottom: 15px;
            border-bottom: 2px solid #ecf0f1;
        }
        
        .card-title {
            font-size: 1.3rem;
            font-weight: 600;
            color: #2c3e50;
        }
        
        .case-item {
            padding: 15px;
            border: 1px solid #ecf0f1;
            border-radius: 10px;
            margin-bottom: 15px;
            transition: all 0.3s ease;
        }
        
        .case-item:hover {
            box-shadow: 0 4px 10px rgba(0,0,0,0.1);
            transform: translateY(-2px);
        }
        
        .case-title {
            font-weight: 600;
            color: #2c3e50;
            margin-bottom: 5px;
        }
        
        .case-meta {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 10px;
            font-size: 0.9rem;
            color: #7f8c8d;
        }
        
        .status-badge {
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 500;
        }
        
        .status-registrado { background: #e3f2fd; color: #1976d2; }
        .status-en_revision { background: #fff3e0; color: #f57c00; }
        .status-asignado { background: #f3e5f5; color: #7b1fa2; }
        .status-en_proceso { background: #e8f5e8; color: #388e3c; }
        .status-resuelto { background: #e8f5e8; color: #2e7d32; }
        .status-cerrado { background: #f5f5f5; color: #616161; }
        
        .notification-item {
            padding: 15px;
            border-left: 4px solid #667eea;
            background: #f8f9fa;
            margin-bottom: 10px;
            border-radius: 0 8px 8px 0;
        }
        
        .notification-title {
            font-weight: 600;
            color: #2c3e50;
            margin-bottom: 5px;
        }
        
        .notification-time {
            font-size: 0.8rem;
            color: #7f8c8d;
        }
        
        .btn-primary {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            padding: 10px 20px;
            border-radius: 8px;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
            transition: all 0.3s ease;
        }
        
        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
        }
        
        .urgency-badge {
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 0.7rem;
            font-weight: 500;
            margin-left: 10px;
        }
        
        .urgency-baja { background: #e8f5e8; color: #2e7d32; }
        .urgency-media { background: #fff3e0; color: #f57c00; }
        .urgency-alta { background: #ffebee; color: #d32f2f; }
        .urgencia-crítica { background: #ffebee; color: #c62828; font-weight: bold; }
        
        @media (max-width: 768px) {
            .sidebar {
                width: 100%;
                height: auto;
                position: relative;
            }
            
            .main-content {
                margin-left: 0;
            }
            
            .content-grid {
                grid-template-columns: 1fr;
            }
            
            .stats-grid {
                grid-template-columns: 1fr;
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
                <li><a href="#" class="active"><i class="fas fa-tachometer-alt"></i> Dashboard</a></li>
                <li><a href="cases.php"><i class="fas fa-folder-open"></i> Mis Casos</a></li>
                <li><a href="appointments.php"><i class="fas fa-calendar-alt"></i> Citas</a></li>
                <li><a href="professionals.php"><i class="fas fa-user-md"></i> Profesionales</a></li>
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
                    <h1>Bienvenido, <?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></h1>
                    <p style="color: #7f8c8d; margin-top: 5px;">Panel de control de R.L. PLUS</p>
                </div>
                <div class="user-info">
                    <div class="user-avatar">
                        <?php echo strtoupper(substr($user['first_name'], 0, 1) . substr($user['last_name'], 0, 1)); ?>
                    </div>
                    <div>
                        <div style="font-weight: 600;"><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></div>
                        <div style="font-size: 0.9rem; color: #7f8c8d;"><?php echo ucfirst($user['user_type']); ?></div>
                    </div>
                </div>
            </div>
            
            <!-- Statistics -->
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-number"><?php echo $stats['total_cases']; ?></div>
                    <div class="stat-label">Total de Casos</div>
                </div>
                <div class="stat-card">
                    <div class="stat-number"><?php echo $stats['active_cases']; ?></div>
                    <div class="stat-label">Casos Activos</div>
                </div>
                <div class="stat-card">
                    <div class="stat-number"><?php echo $stats['resolved_cases']; ?></div>
                    <div class="stat-label">Casos Resueltos</div>
                </div>
                <div class="stat-card">
                    <div class="stat-number"><?php echo count($upcoming_appointments); ?></div>
                    <div class="stat-label">Próximas Citas</div>
                </div>
            </div>
            
            <!-- Content Grid -->
            <div class="content-grid">
                <!-- Recent Cases -->
                <div class="content-card">
                    <div class="card-header">
                        <h3 class="card-title"><i class="fas fa-folder-open"></i> Casos Recientes</h3>
                        <a href="cases.php" class="btn-primary">Ver Todos</a>
                    </div>
                    
                    <?php if (empty($cases)): ?>
                        <p style="text-align: center; color: #7f8c8d; padding: 40px;">
                            No tienes casos registrados aún.<br>
                            <a href="new_case.php" class="btn-primary" style="margin-top: 15px;">Crear Nuevo Caso</a>
                        </p>
                    <?php else: ?>
                        <?php foreach (array_slice($cases, 0, 3) as $case): ?>
                            <div class="case-item">
                                <div class="case-title">
                                    <?php echo htmlspecialchars($case['title']); ?>
                                    <span class="urgency-badge urgency-<?php echo $case['urgency_level']; ?>">
                                        <?php echo ucfirst($case['urgency_level']); ?>
                                    </span>
                                </div>
                                <div style="color: #7f8c8d; font-size: 0.9rem; margin-bottom: 10px;">
                                    <?php echo htmlspecialchars($case['conflict_type_name']); ?>
                                </div>
                                <div class="case-meta">
                                    <span>Caso #<?php echo htmlspecialchars($case['case_number']); ?></span>
                                    <span class="status-badge status-<?php echo $case['status']; ?>">
                                        <?php echo ucfirst(str_replace('_', ' ', $case['status'])); ?>
                                    </span>
                                </div>
                                <?php if ($case['prof_first_name']): ?>
                                    <div style="margin-top: 10px; font-size: 0.9rem; color: #667eea;">
                                        <i class="fas fa-user-md"></i> Profesional asignado: 
                                        <?php echo htmlspecialchars($case['prof_first_name'] . ' ' . $case['prof_last_name']); ?> 
                                        (<?php echo ucfirst($case['profession_type']); ?>)
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                
                <!-- Upcoming Appointments -->
                <div class="content-card">
                    <div class="card-header">
                        <h3 class="card-title"><i class="fas fa-calendar-alt"></i> Próximas Citas</h3>
                        <a href="appointments.php" class="btn-primary">Ver Todas</a>
                    </div>
                    
                    <?php if (empty($upcoming_appointments)): ?>
                        <p style="text-align: center; color: #7f8c8d; padding: 40px;">
                            No tienes citas programadas.<br>
                            <a href="schedule_appointment.php" class="btn-primary" style="margin-top: 15px;">Agendar Cita</a>
                        </p>
                    <?php else: ?>
                        <?php foreach ($upcoming_appointments as $appointment): ?>
                            <div class="notification-item">
                                <div class="notification-title">
                                    <?php echo htmlspecialchars($appointment['title']); ?>
                                </div>
                                <div style="color: #7f8c8d; font-size: 0.9rem; margin: 5px 0;">
                                    <i class="fas fa-user-md"></i> 
                                    <?php echo htmlspecialchars($appointment['prof_first_name'] . ' ' . $appointment['prof_last_name']); ?>
                                    (<?php echo ucfirst($appointment['profession_type']); ?>)
                                </div>
                                <div style="color: #667eea; font-weight: 500;">
                                    <i class="fas fa-calendar"></i> 
                                    <?php echo date('d/m/Y H:i', strtotime($appointment['scheduled_date'])); ?>
                                </div>
                                <div style="margin-top: 10px;">
                                    <span class="status-badge status-<?php echo $appointment['status']; ?>">
                                        <?php echo ucfirst($appointment['status']); ?>
                                    </span>
                                    <span style="margin-left: 10px; font-size: 0.8rem; color: #7f8c8d;">
                                        <?php echo ucfirst($appointment['appointment_type']); ?>
                                    </span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
            
            <!-- Notifications -->
            <div class="content-card" style="margin-top: 20px;">
                <div class="card-header">
                    <h3 class="card-title"><i class="fas fa-bell"></i> Notificaciones Recientes</h3>
                    <a href="notifications.php" class="btn-primary">Ver Todas</a>
                </div>
                
                <?php if (empty($notifications)): ?>
                    <p style="text-align: center; color: #7f8c8d; padding: 40px;">
                        No tienes notificaciones nuevas.
                    </p>
                <?php else: ?>
                    <?php foreach ($notifications as $notification): ?>
                        <div class="notification-item">
                            <div class="notification-title">
                                <?php echo htmlspecialchars($notification['title']); ?>
                            </div>
                            <div style="color: #7f8c8d; margin: 5px 0;">
                                <?php echo htmlspecialchars($notification['message']); ?>
                            </div>
                            <div class="notification-time">
                                <i class="fas fa-clock"></i> 
                                <?php echo date('d/m/Y H:i', strtotime($notification['created_at'])); ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>