-- A package service (service_package_components) is normally handled start
-- to finish by the one therapist assigned to the appointment -- that
-- therapist earns commission on every component (see
-- compute_package_commission() in config.php). Some packages are actually
-- split across different therapists per component (e.g. one therapist does
-- the massage half, another does the add-on). This table records that
-- override, per appointment + component + person slot. No row here for a
-- given appointment/component means "the main assigned therapist did it",
-- exactly like before this table existed.
CREATE TABLE IF NOT EXISTS appointment_package_therapists (
    id INT AUTO_INCREMENT PRIMARY KEY,
    appointment_id INT NOT NULL,
    component_service_id INT NOT NULL,
    therapist_id INT NOT NULL,
    person_slot INT NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_appt_component_slot (appointment_id, component_service_id, person_slot),
    KEY idx_appt (appointment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
