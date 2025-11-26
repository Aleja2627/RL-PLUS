-- Base de datos R.L. PLUS - Resolución Laboral Plus
-- Esquema para plataforma de gestión de conflictos laborales en Colombia

CREATE DATABASE IF NOT EXISTS rl_plus_db;
USE rl_plus_db;

-- Tabla de usuarios
CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) UNIQUE NOT NULL,
    email VARCHAR(100) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    first_name VARCHAR(50) NOT NULL,
    last_name VARCHAR(50) NOT NULL,
    phone VARCHAR(20),
    document_type ENUM('CC', 'CE', 'NIT', 'PASAPORTE') DEFAULT 'CC',
    document_number VARCHAR(20) UNIQUE NOT NULL,
    birth_date DATE,
    city VARCHAR(50),
    department VARCHAR(50),
    address TEXT,
    user_type ENUM('cliente', 'profesional', 'admin') DEFAULT 'cliente',
    status ENUM('activo', 'inactivo', 'pendiente') DEFAULT 'activo',
    profile_image VARCHAR(255),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

-- Tabla de profesionales
CREATE TABLE professionals (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    profession_type ENUM('psicologo', 'abogado', 'terapeuta', 'tecnologo', 'consultor') NOT NULL,
    specialization VARCHAR(100),
    license_number VARCHAR(50),
    years_experience INT,
    bio TEXT,
    consultation_fee DECIMAL(10,2),
    availability_schedule JSON,
    rating DECIMAL(3,2) DEFAULT 0.00,
    total_reviews INT DEFAULT 0,
    is_verified BOOLEAN DEFAULT FALSE,
    verification_date TIMESTAMP NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- Tabla de tipos de conflictos laborales (Colombia)
CREATE TABLE conflict_types (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    description TEXT,
    category ENUM('acoso_laboral', 'acoso_sexual', 'discriminacion', 'despido_injustificado', 'salarios_prestaciones', 'condiciones_trabajo', 'seguridad_social', 'ciberacoso', 'violencia_laboral', 'acoso_escolar') NOT NULL,
    legal_framework TEXT,
    resolution_process TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Tabla de casos
CREATE TABLE cases (
    id INT AUTO_INCREMENT PRIMARY KEY,
    case_number VARCHAR(20) UNIQUE NOT NULL,
    user_id INT NOT NULL,
    conflict_type_id INT NOT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NOT NULL,
    urgency_level ENUM('baja', 'media', 'alta', 'crítica') DEFAULT 'media',
    status ENUM('registrado', 'en_revision', 'asignado', 'en_proceso', 'resuelto', 'cerrado') DEFAULT 'registrado',
    priority_score INT DEFAULT 0,
    assigned_professional_id INT NULL,
    company_name VARCHAR(100),
    company_sector VARCHAR(50),
    company_size ENUM('micro', 'pequeña', 'mediana', 'grande') DEFAULT 'pequeña',
    location VARCHAR(100),
    estimated_resolution_time INT, -- en días
    actual_resolution_time INT, -- en días
    resolution_notes TEXT,
    closure_date TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (conflict_type_id) REFERENCES conflict_types(id),
    FOREIGN KEY (assigned_professional_id) REFERENCES professionals(id)
);

-- Tabla de citas/reuniones
CREATE TABLE appointments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    case_id INT NOT NULL,
    user_id INT NOT NULL,
    professional_id INT NOT NULL,
    appointment_type ENUM('presencial', 'virtual', 'telefonica') DEFAULT 'virtual',
    title VARCHAR(200) NOT NULL,
    description TEXT,
    scheduled_date DATETIME NOT NULL,
    duration_minutes INT DEFAULT 60,
    meeting_link VARCHAR(500),
    meeting_platform ENUM('zoom', 'teams', 'google_meet', 'webex') DEFAULT 'zoom',
    status ENUM('programada', 'confirmada', 'en_curso', 'completada', 'cancelada', 'no_show') DEFAULT 'programada',
    notes TEXT,
    recording_url VARCHAR(500),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (case_id) REFERENCES cases(id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (professional_id) REFERENCES professionals(id)
);

-- Tabla de seguimiento de casos
CREATE CASE case_tracking (
    id INT AUTO_INCREMENT PRIMARY KEY,
    case_id INT NOT NULL,
    professional_id INT NOT NULL,
    tracking_type ENUM('seguimiento', 'evaluacion', 'intervencion', 'cierre') NOT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NOT NULL,
    recommendations TEXT,
    next_steps TEXT,
    emotional_state ENUM('estable', 'ansioso', 'deprimido', 'estresado', 'ira', 'confundido') DEFAULT 'estable',
    risk_level ENUM('bajo', 'medio', 'alto') DEFAULT 'medio',
    attachments JSON,
    follow_up_date DATE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (case_id) REFERENCES cases(id),
    FOREIGN KEY (professional_id) REFERENCES professionals(id)
);

-- Tabla de documentos/evidencias
CREATE TABLE documents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    case_id INT NOT NULL,
    user_id INT NOT NULL,
    document_type ENUM('contrato', 'recibo_pago', 'comunicacion', 'evidencia', 'informe', 'otro') NOT NULL,
    title VARCHAR(200) NOT NULL,
    file_path VARCHAR(500) NOT NULL,
    file_size INT,
    file_type VARCHAR(50),
    description TEXT,
    is_confidential BOOLEAN DEFAULT FALSE,
    uploaded_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (case_id) REFERENCES cases(id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (uploaded_by) REFERENCES users(id)
);

-- Tabla de pagos/servicios
CREATE TABLE payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    case_id INT,
    professional_id INT,
    service_type VARCHAR(100) NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    currency VARCHAR(3) DEFAULT 'COP',
    payment_method ENUM('tarjeta', 'transferencia', 'efectivo', 'pse') DEFAULT 'tarjeta',
    payment_status ENUM('pendiente', 'procesando', 'completado', 'fallido', 'reembolsado') DEFAULT 'pendiente',
    transaction_id VARCHAR(100),
    payment_date TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (case_id) REFERENCES cases(id),
    FOREIGN KEY (professional_id) REFERENCES professionals(id)
);

-- Tabla de notificaciones
CREATE TABLE notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    title VARCHAR(200) NOT NULL,
    message TEXT NOT NULL,
    type ENUM('cita', 'caso', 'pago', 'sistema', 'recordatorio') NOT NULL,
    is_read BOOLEAN DEFAULT FALSE,
    related_id INT,
    related_type VARCHAR(50),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id)
);

-- Tabla de configuración del sistema
CREATE TABLE system_settings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    setting_key VARCHAR(100) UNIQUE NOT NULL,
    setting_value TEXT,
    description TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

-- Tabla de mensajería interna
CREATE TABLE messages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sender_id INT NOT NULL,
    receiver_id INT NOT NULL,
    case_id INT,
    subject VARCHAR(200) NOT NULL,
    message TEXT NOT NULL,
    is_read BOOLEAN DEFAULT FALSE,
    attachments JSON,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (sender_id) REFERENCES users(id),
    FOREIGN KEY (receiver_id) REFERENCES users(id),
    FOREIGN KEY (case_id) REFERENCES cases(id)
);

-- Índices para mejorar el rendimiento
CREATE INDEX idx_users_email ON users(email);
CREATE INDEX idx_users_document ON users(document_number);
CREATE INDEX idx_cases_user ON cases(user_id);
CREATE INDEX idx_cases_status ON cases(status);
CREATE INDEX idx_cases_type ON cases(conflict_type_id);
CREATE INDEX idx_appointments_user ON appointments(user_id);
CREATE INDEX idx_appointments_professional ON appointments(professional_id);
CREATE INDEX idx_appointments_date ON appointments(scheduled_date);
CREATE INDEX idx_documents_case ON documents(case_id);
CREATE INDEX idx_notifications_user ON notifications(user_id);
CREATE INDEX idx_notifications_read ON notifications(is_read);

-- Datos iniciales - Tipos de conflictos laborales en Colombia
INSERT INTO conflict_types (name, description, category, legal_framework, resolution_process) VALUES
('Acoso Laboral', 'Conductas hostiles, humillantes o intimidatorias en el lugar de trabajo', 'acoso_laboral', 'Ley 1010 de 2006, Código Sustantivo del Trabajo', 'Investigación interna, mediación, sanciones disciplinarias'),
('Acoso Sexual', 'Conductas de naturaleza sexual no deseadas en el trabajo', 'acoso_sexual', 'Ley 1010 de 2006, Ley 1257 de 2008', 'Denuncia, investigación, sanciones, acompañamiento psicológico'),
('Discriminación Laboral', 'Trato desigual por razón de raza, género, religión, etc.', 'discriminacion', 'Constitución Política, Código Sustantivo del Trabajo', 'Denuncia, investigación, medidas correctivas'),
('Despido Injustificado', 'Terminación del contrato sin justa causa', 'despido_injustificado', 'Código Sustantivo del Trabajo, Ley 50 de 1990', 'Recurso de reposición, conciliación, demanda laboral'),
('Salarios y Prestaciones', 'Problemas con pago de salarios, horas extras, prestaciones', 'salarios_prestaciones', 'Código Sustantivo del Trabajo, Ley 50 de 1990', 'Reclamo directo, conciliación, acción legal'),
('Condiciones de Trabajo', 'Ambiente laboral inseguro o insalubre', 'condiciones_trabajo', 'Ley 1562 de 2012, Normas SST', 'Inspección, mejoras, seguimiento'),
('Seguridad Social', 'Problemas con afiliación a EPS, pensiones, ARL', 'seguridad_social', 'Ley 100 de 1993', 'Verificación, regularización, acompañamiento'),
('Ciberacoso', 'Acoso a través de medios digitales y redes sociales', 'ciberacoso', 'Ley 1273 de 2009, Ley 1620 de 2013', 'Recolección de evidencia, denuncia, medidas de protección'),
('Violencia Laboral', 'Agresiones físicas o verbales en el trabajo', 'violencia_laboral', 'Ley 1010 de 2006, Código Penal', 'Denuncia, investigación, medidas de protección'),
('Acoso Escolar', 'Acoso en contextos educativos y formación laboral', 'acoso_escolar', 'Ley 1620 de 2013', 'Protocolo institucional, acompañamiento psicológico');

-- Configuración inicial del sistema
INSERT INTO system_settings (setting_key, setting_value, description) VALUES
('company_name', 'R.L. PLUS - Resolución Laboral Plus', 'Nombre de la empresa'),
('company_email', 'info@rlplus.com.co', 'Correo principal'),
('company_phone', '+57 1 123-4567', 'Teléfono de contacto'),
('company_address', 'Bogotá D.C., Colombia', 'Dirección principal'),
('session_timeout', '3600', 'Tiempo de sesión en segundos'),
('max_file_size', '10485760', 'Tamaño máximo de archivo en bytes (10MB)'),
('allowed_file_types', 'pdf,doc,docx,jpg,jpeg,png', 'Tipos de archivo permitidos'),
('consultation_fee_base', '150000', 'Tarifa base de consulta en COP'),
('currency', 'COP', 'Moneda predeterminada'),
('timezone', 'America/Bogota', 'Zona horaria'),
('appointment_duration', '60', 'Duración predeterminada de citas en minutos'),
('max_concurrent_cases', '50', 'Máximo de casos concurrentes por profesional'),
('case_priority_algorithm', 'weighted_score', 'Algoritmo de priorización de casos'),
('data_retention_days', '2555', 'Días de retención de datos (7 años)'),
('backup_frequency', 'daily', 'Frecuencia de respaldo'),
('maintenance_mode', 'false', 'Modo de mantenimiento'),
('terms_version', '1.0', 'Versión de términos y condiciones'),
('privacy_policy_version', '1.0', 'Versión de política de privacidad');