CREATE DATABASE IF NOT EXISTS workernet_practica CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE workernet_practica;

CREATE TABLE usuarios (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL,
    correo VARCHAR(100) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    rol ENUM('empleado', 'jefe', 'rrhh') NOT NULL DEFAULT 'empleado',
    departamento VARCHAR(80) NOT NULL,
    creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE tipos_permiso (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(60) NOT NULL,
    requiere_comprobante BOOLEAN DEFAULT FALSE
);

CREATE TABLE solicitudes_permiso (
    id INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id INT NOT NULL,
    tipo_permiso_id INT NOT NULL,
    fecha_inicio DATETIME NOT NULL,
    fecha_fin DATETIME NOT NULL,
    motivo TEXT NOT NULL,
    archivo_adjunto VARCHAR(255) NULL,
    estado ENUM('pendiente', 'aprobado', 'rechazado') DEFAULT 'pendiente',
    comentario_jefe TEXT NULL,
    revisado_por INT NULL,
    creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id),
    FOREIGN KEY (tipo_permiso_id) REFERENCES tipos_permiso(id),
    FOREIGN KEY (revisado_por) REFERENCES usuarios(id)
);

INSERT INTO usuarios (nombre, correo, password, rol, departamento) VALUES
('Gerardo Colocho', 'gerardo@conacyt.gob.sv', '1234', 'empleado', 'Tecnologías de Información'),
('Jaime Pérez', 'jaime@conacyt.gob.sv', '1234', 'jefe', 'Tecnologías de Información'),
('Ana Martínez', 'ana.rrhh@conacyt.gob.sv', '1234', 'rrhh', 'Desarrollo Humano');

INSERT INTO tipos_permiso (nombre, requiere_comprobante) VALUES
('Cita Médica / ISSS', TRUE),
('Permiso Personal', FALSE),
('Vacaciones Anuales', FALSE),
('Duelo / Emergencia Familiar', TRUE);