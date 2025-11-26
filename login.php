<?php
require_once 'config/database.php';

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    if ($action === 'login') {
        $username = sanitizeInput($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        
        if (empty($username) || empty($password)) {
            $error = 'Por favor complete todos los campos.';
        } else {
            try {
                $stmt = $pdo->prepare("SELECT id, username, email, password, first_name, last_name, user_type, status FROM users WHERE username = ? OR email = ?");
                $stmt->execute([$username, $username]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($user && password_verify($password, $user['password'])) {
                    if ($user['status'] === 'activo') {
                        $_SESSION['user_id'] = $user['id'];
                        $_SESSION['username'] = $user['username'];
                        $_SESSION['email'] = $user['email'];
                        $_SESSION['first_name'] = $user['first_name'];
                        $_SESSION['last_name'] = $user['last_name'];
                        $_SESSION['user_type'] = $user['user_type'];
                        $_SESSION['last_activity'] = time();
                        
                        // Redirigir según tipo de usuario
                        switch ($user['user_type']) {
                            case 'admin':
                                header('Location: admin/dashboard.php');
                                break;
                            case 'profesional':
                                header('Location: professional/dashboard.php');
                                break;
                            default:
                                header('Location: user/dashboard.php');
                                break;
                        }
                        exit;
                    } else {
                        $error = 'Su cuenta está inactiva. Contacte al administrador.';
                    }
                } else {
                    $error = 'Usuario o contraseña incorrectos.';
                }
            } catch (PDOException $e) {
                $error = 'Error en el sistema. Por favor intente nuevamente.';
            }
        }
    } elseif ($action === 'register') {
        // Procesar registro
        $full_name = sanitizeInput($_POST['full_name'] ?? '');
        $username = sanitizeInput($_POST['username'] ?? '');
        $email = sanitizeInput($_POST['email'] ?? '');
        $phone = sanitizeInput($_POST['phone'] ?? '');
        $address = sanitizeInput($_POST['address'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirm_password = $_POST['confirm_password'] ?? '';
        
        // Validaciones
        if (empty($full_name) || empty($username) || empty($email) || empty($phone) || empty($password)) {
            $error = 'Por favor complete todos los campos obligatorios.';
        } elseif ($password !== $confirm_password) {
            $error = 'Las contraseñas no coinciden.';
        } elseif (strlen($password) < 8) {
            $error = 'La contraseña debe tener al menos 8 caracteres.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'El correo electrónico no es válido.';
        } else {
            try {
                // Verificar si el usuario ya existe
                $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
                $stmt->execute([$username, $email]);
                if ($stmt->fetch()) {
                    $error = 'El usuario o email ya están registrados.';
                } else {
                    // Dividir nombre completo en nombre y apellido
                    $name_parts = explode(' ', trim($full_name), 2);
                    $first_name = $name_parts[0];
                    $last_name = isset($name_parts[1]) ? $name_parts[1] : '';
                    
                    // Generar valores predeterminados para campos obligatorios
                    $document_type = 'CC'; // Tipo de documento por defecto
                    $document_number = 'TEMP' . time(); // Número temporal único
                    $birth_date = date('Y-m-d', strtotime('-25 years')); // Fecha de nacimiento predeterminada
                    $city = 'No especificada';
                    $department = 'No especificado';
                    $user_type = 'cliente';
                    $status = 'activo';
                    
                    // Insertar nuevo usuario con todos los campos obligatorios
                    $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare("INSERT INTO users (first_name, last_name, username, email, password, phone, document_type, document_number, birth_date, city, department, address, user_type, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$first_name, $last_name, $username, $email, $hashed_password, $phone, $document_type, $document_number, $birth_date, $city, $department, $address, $user_type, $status]);
                    
                    $success = 'Registro exitoso. Ahora puede iniciar sesión.';
                }
            } catch (PDOException $e) {
                $error = 'Error en el registro. Por favor intente nuevamente.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>R.L. PLUS - Iniciar Sesión</title>
    <link rel="stylesheet" href="styles.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        .login-container {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            padding: 20px;
        }
        
        .login-card {
            background: white;
            border-radius: 20px;
            box-shadow: 0 20px 40px rgba(0,0,0,0.1);
            overflow: hidden;
            width: 100%;
            max-width: 800px;
            display: flex;
            min-height: 500px;
        }
        
        .login-info {
            background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%);
            color: white;
            padding: 40px;
            flex: 1;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }
        
        .login-form-container {
            flex: 1;
            padding: 40px;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }
        
        .logo-container {
            text-align: center;
            margin-bottom: 30px;
        }
        
        .logo {
            font-size: 2.5rem;
            font-weight: 700;
            color: #667eea;
            margin-bottom: 10px;
        }
        
        .logo-subtitle {
            color: #7f8c8d;
            font-size: 0.9rem;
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
        
        .form-input {
            width: 100%;
            padding: 12px 15px;
            border: 2px solid #ecf0f1;
            border-radius: 10px;
            font-size: 14px;
            transition: all 0.3s ease;
        }
        
        .form-input:focus {
            outline: none;
            border-color: #667eea;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
        }
        
        .btn-primary {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            padding: 12px 30px;
            border-radius: 25px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            width: 100%;
        }
        
        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 20px rgba(102, 126, 234, 0.3);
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
        
        .toggle-form {
            text-align: center;
            margin-top: 20px;
            color: #7f8c8d;
        }
        
        .toggle-form a {
            color: #667eea;
            text-decoration: none;
            font-weight: 600;
        }
        
        .register-form {
            display: none;
        }
        
        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
        }
        
        @media (max-width: 768px) {
            .login-card {
                flex-direction: column;
                max-width: 400px;
            }
            
            .login-info {
                padding: 30px 20px;
            }
            
            .form-row {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <div class="login-container">
        <div class="login-card">
            <div class="login-info">
                <h1 style="font-size: 2rem; margin-bottom: 20px;">Bienvenido a R.L. PLUS</h1>
                <p style="font-size: 1.1rem; line-height: 1.6; margin-bottom: 30px;">
                    Plataforma integral de resolución de conflictos laborales en Colombia. 
                    Conectamos profesionales especializados con quienes necesitan apoyo legal, 
                    psicológico y tecnológico.
                </p>
                <div style="margin-top: auto;">
                    <div style="margin-bottom: 15px;">
                        <i class="fas fa-shield-alt" style="margin-right: 10px;"></i>
                        <span>Seguridad y confidencialidad garantizada</span>
                    </div>
                    <div style="margin-bottom: 15px;">
                        <i class="fas fa-users" style="margin-right: 10px;"></i>
                        <span>Red de profesionales verificados</span>
                    </div>
                    <div>
                        <i class="fas fa-gavel" style="margin-right: 10px;"></i>
                        <span>Especialistas en derecho laboral colombiano</span>
                    </div>
                </div>
            </div>
            
            <div class="login-form-container">
                <!-- Formulario de Login -->
                <div id="loginForm" class="login-form">
                    <div class="logo-container">
                        <div class="logo">R.L. PLUS</div>
                        <div class="logo-subtitle">Resolución Laboral Plus</div>
                    </div>
                    
                    <?php if ($error): ?>
                        <div class="alert alert-error">
                            <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($error); ?>
                        </div>
                    <?php endif; ?>
                    
                    <?php if ($success): ?>
                        <div class="alert alert-success">
                            <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($success); ?>
                        </div>
                    <?php endif; ?>
                    
                    <form method="POST">
                        <input type="hidden" name="action" value="login">
                        
                        <div class="form-group">
                            <label class="form-label">Usuario o Email</label>
                            <input type="text" name="username" class="form-input" required>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">Contraseña</label>
                            <input type="password" name="password" class="form-input" required>
                        </div>
                        
                        <button type="submit" class="btn-primary">
                            <i class="fas fa-sign-in-alt"></i> Iniciar Sesión
                        </button>
                    </form>
                    
                    <div class="toggle-form">
                        ¿No tienes una cuenta? <a href="#" onclick="toggleForms()">Regístrate aquí</a>
                    </div>
                </div>
                
                <!-- Formulario de Registro -->
                <div id="registerForm" class="register-form">
                    <div class="logo-container">
                        <div class="logo">R.L. PLUS</div>
                        <div class="logo-subtitle">Crear Nueva Cuenta</div>
                    </div>
                    
                    <?php if ($error): ?>
                        <div class="alert alert-error">
                            <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars($error); ?>
                        </div>
                    <?php endif; ?>
                    
                    <form method="POST">
                        <input type="hidden" name="action" value="register">
                        
                        <div class="form-group">
                            <label class="form-label">Nombre Completo</label>
                            <input type="text" name="full_name" class="form-input" required>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">Usuario</label>
                            <input type="text" name="username" class="form-input" required>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">Correo Electrónico</label>
                            <input type="email" name="email" class="form-input" required>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">Teléfono</label>
                            <input type="tel" name="phone" class="form-input" required>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">Dirección (Opcional)</label>
                            <input type="text" name="address" class="form-input" placeholder="Calle, número, barrio">
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">Crear Contraseña</label>
                            <input type="password" name="password" class="form-input" required>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">Confirmar Contraseña</label>
                            <input type="password" name="confirm_password" class="form-input" required>
                        </div>
                        
                        <button type="submit" class="btn-primary">
                            <i class="fas fa-user-plus"></i> Registrarse
                        </button>
                    </form>
                    
                    <div class="toggle-form">
                        ¿Ya tienes una cuenta? <a href="#" onclick="toggleForms()">Inicia Sesión</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <script>
        function toggleForms() {
            const loginForm = document.getElementById('loginForm');
            const registerForm = document.getElementById('registerForm');
            
            // Verificar si el formulario de login está visible
            if (loginForm.style.display === 'none' || window.getComputedStyle(loginForm).display === 'none') {
                loginForm.style.display = 'block';
                registerForm.style.display = 'none';
            } else {
                loginForm.style.display = 'none';
                registerForm.style.display = 'block';
            }
        }
        
        // Mostrar formulario de registro si hay error de registro o si se accede con action=register
        <?php if (($error && isset($_POST['action']) && $_POST['action'] === 'register') || (isset($_GET['action']) && $_GET['action'] === 'register')): ?>
            document.getElementById('loginForm').style.display = 'none';
            document.getElementById('registerForm').style.display = 'block';
        <?php endif; ?>
    </script>
</body>
</html>