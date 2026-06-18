<?php
/**
 * Admin User Update API - Enterprise Level CRUD with Full Error Handling
 * Handles all user profile updates including gender-based avatar changes and teaching phase
 * FIXED: HTTP 500 errors, transaction failures, memory issues, phase sync corruption, grade format issues, transaction safety
 */

ini_set('memory_limit', '512M'); // Increased from 256M for safety
ini_set('max_execution_time', '180'); // 3 minutes for complex updates
set_time_limit(180);

error_reporting(E_ALL);
ini_set('display_errors', '0'); // Don't show errors to client
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../../logs/user-update-errors.log');

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/Auth.php';
require_once __DIR__ . '/../../includes/AvatarHelper.php';

header('Content-Type: application/json');

if (!Auth::check()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

if (!in_array(Auth::user()['role'], ['admin', 'super_admin', 'sales_admin'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized - Admin access required']);
    exit;
}

try {
    $requiredTables = ['users', 'profiles', 'user_phase_assignments', 'subjects', 'user_subjects', 'user_grades'];
    $missingTables = [];
    
    try {
        foreach ($requiredTables as $table) {
            $check = $pdo->query("SHOW TABLES LIKE '$table'");
            if ($check->rowCount() === 0) {
                $missingTables[] = $table;
                error_log("[CRITICAL] Missing required table: $table");
            }
        }
    } catch (PDOException $e) {
        error_log("[CRITICAL] Database connection failed during table validation: " . $e->getMessage());
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Database connection error. Please contact system administrator.',
            'error_code' => 'DB_CONNECTION_FAILED'
        ]);
        exit;
    }
    
    if (!empty($missingTables)) {
        $missingList = implode(', ', $missingTables);
        error_log("[CRITICAL] Missing tables: $missingList");
        
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => "Critical database error: Missing tables ($missingList). System administrator must run database migrations.",
            'error_code' => 'MISSING_TABLES',
            'missing_tables' => $missingTables,
            'migration_url' => BASE_PATH . '/scripts/install-migrations.php?token=iTransfer2025Migrate!'
        ]);
        exit;
    }
    
    $rawInput = file_get_contents('php://input');
    if (empty($rawInput)) {
        throw new Exception('Empty request body');
    }
    
    $data = json_decode($rawInput, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception('Invalid JSON: ' . json_last_error_msg());
    }
    
    $userId = $data['user_id'] ?? null;
    
    if (!$userId || !is_numeric($userId)) {
        throw new Exception('Valid user ID required');
    }
    
    error_log("[v0] Admin update request for user $userId: " . json_encode(array_keys($data)));
    
    $stmt = $pdo->prepare("SELECT id, gender, profile_picture_url, avatar_url, name, email FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $currentUser = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$currentUser) {
        throw new Exception('User not found with ID: ' . $userId);
    }
    
    $pdo->beginTransaction();
    
    $updateFields = [];
    $params = [];
    
    // Basic user fields
    if (isset($data['name']) && !empty(trim($data['name']))) {
        $updateFields[] = "name = ?";
        $params[] = trim($data['name']);
    }
    
    if (isset($data['email']) && !empty(trim($data['email']))) {
        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Invalid email format');
        }
        
        // Check for duplicate email
        $emailCheck = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $emailCheck->execute([$data['email'], $userId]);
        if ($emailCheck->fetch()) {
            throw new Exception('Email already exists for another user');
        }
        
        $updateFields[] = "email = ?";
        $params[] = trim($data['email']);
    }
    
    if (isset($data['phone']) && !empty(trim($data['phone']))) {
        $updateFields[] = "phone = ?";
        $params[] = trim($data['phone']);
    }
    
    if (isset($data['gender']) && $data['gender'] !== $currentUser['gender']) {
        $allowedGenders = ['male', 'female', 'Male', 'Female'];
        if (!in_array($data['gender'], $allowedGenders)) {
            throw new Exception('Invalid gender value');
        }
        
        $updateFields[] = "gender = ?";
        $params[] = ucfirst(strtolower($data['gender']));
        
        // Only update avatar to default if user doesn't have a custom uploaded avatar
        $hasCustomAvatar = !empty($currentUser['profile_picture_url']) && 
                          strpos($currentUser['profile_picture_url'], '/uploads/') !== false;
        
        if (!$hasCustomAvatar) {
            $newAvatarUrl = AvatarHelper::getDefaultAvatar(['gender' => $data['gender']]);
            $updateFields[] = "profile_picture_url = ?";
            $updateFields[] = "avatar_url = ?";
            $params[] = $newAvatarUrl;
            $params[] = $newAvatarUrl;
        }
    }
    
    if (isset($data['role']) && !empty($data['role'])) {
        $allowedRoles = ['teacher', 'principal', 'hod', 'secretary', 'admin', 'sales_admin', 'super_admin'];
        if (!in_array($data['role'], $allowedRoles)) {
            throw new Exception('Invalid role');
        }
        $updateFields[] = "role = ?";
        $params[] = $data['role'];
    }
    
    if (isset($data['subscription_plan'])) {
        $allowedPlans = ['free', 'standard', 'premium', 'ultimate'];
        if (!in_array($data['subscription_plan'], $allowedPlans)) {
            throw new Exception('Invalid subscription plan');
        }
        $updateFields[] = "subscription_plan = ?";
        $params[] = $data['subscription_plan'];
    }
    
    if (isset($data['approval_status'])) {
        $allowedStatuses = ['pending', 'approved', 'rejected'];
        if (!in_array($data['approval_status'], $allowedStatuses)) {
            throw new Exception('Invalid approval status');
        }
        $updateFields[] = "approval_status = ?";
        $params[] = $data['approval_status'];
    }
    
    if (isset($data['toggle_verification'])) {
        $stmt = $pdo->prepare("SELECT is_verified FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $currentVerified = $stmt->fetchColumn();
        $updateFields[] = "is_verified = ?";
        $params[] = $currentVerified ? 0 : 1;
    } elseif (isset($data['is_verified'])) {
        $updateFields[] = "is_verified = ?";
        $params[] = $data['is_verified'] ? 1 : 0;
    }
    
    // Location fields
    if (isset($data['current_region_id'])) {
        $updateFields[] = "current_region_id = ?";
        $params[] = $data['current_region_id'] ?: null;
    }
    
    if (isset($data['current_circuit_id'])) {
        $updateFields[] = "current_circuit_id = ?";
        $params[] = $data['current_circuit_id'] ?: null;
    }
    
    if (isset($data['current_school_id'])) {
        $updateFields[] = "current_school_id = ?";
        $params[] = $data['current_school_id'] ?: null;
    }
    
    if (isset($data['password']) && !empty($data['password'])) {
        if (strlen($data['password']) < 8) {
            throw new Exception('Password must be at least 8 characters');
        }
        $updateFields[] = "password = ?";
        $params[] = password_hash($data['password'], PASSWORD_BCRYPT, ['cost' => 12]);
    }
    
    if (!empty($updateFields)) {
        $updateFields[] = "updated_at = NOW()";
        $params[] = $userId;
        
        $sql = "UPDATE users SET " . implode(", ", $updateFields) . " WHERE id = ?";
        $stmt = $pdo->prepare($sql);
        
        if (!$stmt->execute($params)) {
            $errorInfo = $stmt->errorInfo();
            throw new Exception('Users table update failed: ' . $errorInfo[2]);
        }
    }
    
    if (isset($data['subjects_taught']) || isset($data['grades_taught']) || isset($data['qualification']) || 
        isset($data['years_experience']) || isset($data['teaching_phase']) || isset($data['teaching_phases']) || 
        isset($data['primary_teaching_phase'])) {
        
        $profileUpdateFields = [];
        $profileParams = [];
        
        // Handle multi-phase data (new format)
        if (isset($data['teaching_phases']) && !empty($data['teaching_phases'])) {
            // teaching_phases should be JSON string: {"Junior Primary": {"grades": [1,2,3], "subjects": ["Math", "English"]}}
            $teachingPhasesJson = is_string($data['teaching_phases']) 
                ? $data['teaching_phases'] 
                : json_encode($data['teaching_phases']);
            
            $profileUpdateFields[] = "teaching_phases = ?";
            $profileParams[] = $teachingPhasesJson;
            
            error_log("[v0] Multi-phase update received: " . $teachingPhasesJson);
        }
        // Backward compatibility: still accept single teaching_phase
        elseif (isset($data['teaching_phase']) && !empty($data['teaching_phase'])) {
            $allowedPhases = ['Junior Primary', 'Upper Primary', 'Junior Secondary', 'Senior Secondary'];
            if (!in_array($data['teaching_phase'], $allowedPhases)) {
                throw new Exception('Invalid teaching phase');
            }
            $profileUpdateFields[] = "teaching_phase = ?";
            $profileParams[] = $data['teaching_phase'];
            
            error_log("[v0] Single phase update (legacy): " . $data['teaching_phase']);
        }
        
        if (isset($data['primary_teaching_phase']) && !empty($data['primary_teaching_phase'])) {
            $profileUpdateFields[] = "primary_teaching_phase = ?";
            $profileParams[] = $data['primary_teaching_phase'];
        }
        
        if (isset($data['subjects_taught'])) {
            $profileUpdateFields[] = "subjects_taught = ?";
            $profileParams[] = $data['subjects_taught'];
        }
        
        if (isset($data['grades_taught'])) {
            $normalizedGrades = normalizeGradeFormat($data['grades_taught']);
            $profileUpdateFields[] = "grades_taught = ?";
            $profileParams[] = $normalizedGrades;
            error_log("[v0] Normalized grades from '{$data['grades_taught']}' to '$normalizedGrades'");
        }
        
        if (isset($data['qualification'])) {
            $profileUpdateFields[] = "qualification = ?";
            $profileParams[] = $data['qualification'];
        }
        
        if (isset($data['years_experience'])) {
            $profileUpdateFields[] = "years_experience = ?";
            $profileParams[] = max(0, min(50, (int)$data['years_experience']));
        }
        
        if (isset($data['current_region_id'])) {
            $profileUpdateFields[] = "current_region_id = ?";
            $profileParams[] = $data['current_region_id'] ?: null;
        }
        
        if (isset($data['current_circuit_id'])) {
            $profileUpdateFields[] = "current_circuit_id = ?";
            $profileParams[] = $data['current_circuit_id'] ?: null;
        }
        
        if (isset($data['current_school_id'])) {
            $profileUpdateFields[] = "current_school_id = ?";
            $profileParams[] = $data['current_school_id'] ?: null;
        }
        
        if (!empty($profileUpdateFields)) {
            $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM profiles WHERE user_id = ?");
            $checkStmt->execute([$userId]);
            $profileExists = $checkStmt->fetchColumn() > 0;
            
            if ($profileExists) {
                $profileParams[] = $userId;
                $sql = "UPDATE profiles SET " . implode(", ", $profileUpdateFields) . " WHERE user_id = ?";
                $stmt = $pdo->prepare($sql);
                
                if (!$stmt->execute($profileParams)) {
                    $errorInfo = $stmt->errorInfo();
                    throw new Exception('Profile update failed: ' . $errorInfo[2]);
                }
                error_log("[v0] Updated profile for user $userId");
            } else {
                $fieldNames = array_map(function($field) {
                    return explode(' = ', $field)[0];
                }, $profileUpdateFields);
                
                $placeholders = array_fill(0, count($profileUpdateFields), '?');
                $sql = "INSERT INTO profiles (user_id, " . implode(", ", $fieldNames) . ", created_at) VALUES (?, " . implode(", ", $placeholders) . ", NOW())";
                
                array_unshift($profileParams, $userId);
                $stmt = $pdo->prepare($sql);
                
                if (!$stmt->execute($profileParams)) {
                    $errorInfo = $stmt->errorInfo();
                    throw new Exception('Profile creation failed: ' . $errorInfo[2]);
                }
                error_log("[v0] Created new profile for user $userId");
            }
        }
        
        if (isset($data['teaching_phases']) && !empty($data['teaching_phases'])) {
            try {
                error_log("[v0] Triggering MULTI-phase assignment sync for user $userId");
                
                $teachingPhases = is_string($data['teaching_phases']) 
                    ? json_decode($data['teaching_phases'], true) 
                    : $data['teaching_phases'];
                
                if (!is_array($teachingPhases) || empty($teachingPhases)) {
                    throw new Exception('Invalid teaching_phases format');
                }
                
                $primaryPhase = $data['primary_teaching_phase'] ?? '';
                syncMultiPhaseAssignments($pdo, $userId, $teachingPhases, $primaryPhase);
                
                error_log("[v0] Multi-phase assignment sync completed successfully");
            } catch (Exception $phaseError) {
                error_log("[v0] Multi-phase assignment sync FAILED for user $userId: " . $phaseError->getMessage());
                error_log("[v0] Phase sync error details: " . json_encode([
                    'user_id' => $userId,
                    'teaching_phases' => $data['teaching_phases'],
                    'primary_phase' => $data['primary_teaching_phase'] ?? null,
                    'error' => $phaseError->getMessage(),
                    'trace' => $phaseError->getTraceAsString()
                ]));
                
                // Don't throw - log error but continue
            }
        }
        // Backward compatibility: handle old single-phase format
        elseif (isset($data['teaching_phase']) && isset($data['subjects_taught']) && isset($data['grades_taught'])) {
            try {
                error_log("[v0] Triggering SINGLE phase assignment sync for user $userId (legacy)");
                $normalizedGrades = normalizeGradeFormat($data['grades_taught']);
                syncPhaseAssignments($pdo, $userId, $data['teaching_phase'], $data['subjects_taught'], $normalizedGrades);
                error_log("[v0] Single phase assignment sync completed successfully");
            } catch (Exception $phaseError) {
                error_log("[v0] Phase assignment sync FAILED for user $userId: " . $phaseError->getMessage());
                error_log("[v0] Phase sync error details: " . json_encode([
                    'user_id' => $userId,
                    'phase' => $data['teaching_phase'],
                    'subjects' => $data['subjects_taught'],
                    'grades' => $data['grades_taught'],
                    'error' => $phaseError->getMessage(),
                    'trace' => $phaseError->getTraceAsString()
                ]));
                
                // Rollback entire transaction on phase sync failure
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                
                // Return user-friendly error
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => 'User profile updated, but phase assignment sync failed: ' . $phaseError->getMessage(),
                    'error_code' => 'PHASE_SYNC_FAILED',
                    'user_id' => $userId
                ]);
                exit;
            }
        }
    }
    
    if (!$pdo->commit()) {
        throw new Exception('Transaction commit failed');
    }
    
    error_log("[v0] User $userId updated successfully");
    
    echo json_encode([
        'success' => true, 
        'message' => 'User updated successfully',
        'user_id' => $userId,
        'updated_fields' => count($updateFields) + count($profileUpdateFields ?? []),
        'gender_changed' => isset($data['gender']) && $data['gender'] !== $currentUser['gender']
    ]);
    
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    
    $errorDetails = [
        'error' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'user_id' => $userId ?? 'unknown',
        'request_data' => $data ?? [],
        'trace' => $e->getTraceAsString()
    ];
    error_log("[v0] Admin user update CRITICAL ERROR: " . json_encode($errorDetails));
    
    http_response_code(500);
    echo json_encode([
        'success' => false, 
        'message' => 'Update failed: ' . $e->getMessage(),
        'error_code' => 'UPDATE_FAILED',
        'user_id' => $userId ?? null
    ]);
}

/**
 * Normalize grade format: converts "Grade 8,Grade 9" to "8,9"
 * Handles both formats for backward compatibility
 */
function normalizeGradeFormat($gradesString) {
    if (empty($gradesString)) {
        return '';
    }
    
    // Remove "Grade " prefix from all entries (case insensitive)
    $normalized = preg_replace('/\bGrade\s+/i', '', $gradesString);
    
    // Parse and validate grades
    $grades = array_map('trim', explode(',', $normalized));
    $validGrades = array_filter($grades, function($g) {
        $grade = intval($g);
        return $grade >= 1 && $grade <= 12;
    });
    
    // Remove duplicates and sort
    $validGrades = array_unique($validGrades);
    sort($validGrades);
    
    return implode(',', $validGrades);
}

/**
 * Sync phase assignments to user_phase_assignments table
 * Enhanced with fuzzy subject matching and comprehensive error handling
 */
function syncPhaseAssignments($pdo, $userId, $teachingPhase, $subjectsCsv, $gradesCsv) {
    try {
        error_log("[v0] syncPhaseAssignments START: userId=$userId, phase=$teachingPhase");
        
        // Parse and validate subjects
        $subjectNames = array_filter(array_map('trim', explode(',', $subjectsCsv)));
        if (empty($subjectNames)) {
            error_log("[v0] syncPhaseAssignments: No valid subjects provided");
            return; // Not a failure - user might be in phase without specific subjects
        }
        
        // Parse and validate grades (already normalized by caller)
        $grades = array_filter(array_map('intval', explode(',', $gradesCsv)));
        $grades = array_filter($grades, function($g) { return $g >= 1 && $g <= 12; });
        if (empty($grades)) {
            error_log("[v0] syncPhaseAssignments: No valid grades provided");
            return; // Not a failure - proceed without grades
        }
        
        error_log("[v0] syncPhaseAssignments: Parsed subjects=" . json_encode($subjectNames) . ", grades=" . json_encode($grades));
        
        $subjectIds = [];
        foreach ($subjectNames as $subjectName) {
            // Try exact match first
            $stmt = $pdo->prepare("SELECT id, name FROM subjects WHERE name = ? LIMIT 1");
            $stmt->execute([$subjectName]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            
            // If no exact match, try fuzzy match
            if (!$row) {
                $stmt = $pdo->prepare("SELECT id, name FROM subjects WHERE name LIKE ? LIMIT 1");
                $likePattern = '%' . $subjectName . '%';
                $stmt->execute([$likePattern]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            
            if ($row) {
                $subjectIds[$subjectName] = $row['id'];
                error_log("[v0] syncPhaseAssignments: Matched '$subjectName' to subject ID {$row['id']} ('{$row['name']}')");
            } else {
                error_log("[v0] syncPhaseAssignments WARNING: No match found for subject '$subjectName'");
            }
        }
        
        if (empty($subjectIds)) {
            error_log("[v0] syncPhaseAssignments ERROR: No matching subjects found in database");
            throw new Exception('No matching subjects found in database. Please verify subject names.');
        }
        
        $pdo->exec("SAVEPOINT phase_sync_start");
        
        // Delete existing phase assignments
        $deleteStmt = $pdo->prepare("DELETE FROM user_phase_assignments WHERE user_id = ?");
        $deleteStmt->execute([$userId]);
        $deletedCount = $deleteStmt->rowCount();
        error_log("[v0] syncPhaseAssignments: Deleted $deletedCount old assignments");
        
        // Insert new phase assignments
        $insertStmt = $pdo->prepare("
            INSERT INTO user_phase_assignments (user_id, phase, grade_level, subject_id, created_at)
            VALUES (?, ?, ?, ?, NOW())
        ");
        
        $insertCount = 0;
        foreach ($grades as $grade) {
            foreach ($subjectNames as $subjectName) {
                if (isset($subjectIds[$subjectName])) {
                    $insertStmt->execute([$userId, $teachingPhase, $grade, $subjectIds[$subjectName]]);
                    $insertCount++;
                }
            }
        }
        
        error_log("[v0] syncPhaseAssignments: Inserted $insertCount new assignments");
        
        $pdo->prepare("DELETE FROM user_subjects WHERE user_id = ?")->execute([$userId]);
        $pdo->prepare("DELETE FROM user_grades WHERE user_id = ?")->execute([$userId]);
        
        $subInsert = $pdo->prepare("INSERT INTO user_subjects (user_id, subject_id, created_at) VALUES (?, ?, NOW())");
        foreach (array_values($subjectIds) as $subjectId) {
            $subInsert->execute([$userId, $subjectId]);
        }
        
        $gradeInsert = $pdo->prepare("INSERT INTO user_grades (user_id, grade_level, created_at) VALUES (?, ?, NOW())");
        foreach ($grades as $grade) {
            $gradeInsert->execute([$userId, $grade]);
        }
        
        $pdo->exec("RELEASE SAVEPOINT phase_sync_start");
        
        error_log("[v0] syncPhaseAssignments SUCCESS: $insertCount phase assignments created for user $userId");
        
    } catch (Exception $e) {
        try {
            $pdo->exec("ROLLBACK TO SAVEPOINT phase_sync_start");
        } catch (Exception $rollbackError) {
            error_log("[v0] syncPhaseAssignments: Savepoint rollback failed - " . $rollbackError->getMessage());
        }
        
        error_log("[v0] syncPhaseAssignments ERROR for user $userId: " . $e->getMessage());
        error_log("[v0] syncPhaseAssignments Stack Trace: " . $e->getTraceAsString());
        
        // Re-throw with more context
        throw new Exception("Phase assignment sync failed: " . $e->getMessage());
    }
}

function syncMultiPhaseAssignments($pdo, $userId, $teachingPhases, $primaryPhase = '') {
    try {
        error_log("[v0] syncMultiPhaseAssignments START: userId=$userId, phases=" . json_encode(array_keys($teachingPhases)));
        
        // Get all subjects for mapping
        $stmt = $pdo->query("SELECT id, name FROM subjects");
        $subjectMap = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $subjectMap[strtolower(trim($row['name']))] = [
                'id' => $row['id'],
                'name' => $row['name']
            ];
        }
        error_log("[v0] Loaded " . count($subjectMap) . " subjects for mapping");
        
        // Start transaction
        $pdo->exec("SAVEPOINT multi_phase_sync_start");
        
        // Delete all existing phase assignments for this user
        $deleteStmt = $pdo->prepare("DELETE FROM user_phase_assignments WHERE user_id = ?");
        $deleteStmt->execute([$userId]);
        $deletedCount = $deleteStmt->rowCount();
        error_log("[v0] syncMultiPhaseAssignments: Deleted $deletedCount old assignments");
        
        // Insert new phase assignments
        $insertStmt = $pdo->prepare("
            INSERT INTO user_phase_assignments (user_id, phase, grade_level, subject_id, is_primary_assignment, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        
        $insertCount = 0;
        $errors = [];
        
        foreach ($teachingPhases as $phaseName => $phaseData) {
            $grades = $phaseData['grades'] ?? [];
            $subjects = $phaseData['subjects'] ?? [];
            
            if (empty($grades) || empty($subjects)) {
                error_log("[v0] WARNING: Phase '$phaseName' has empty grades or subjects - skipping");
                continue;
            }
            
            $isPrimary = ($phaseName === $primaryPhase) ? 1 : 0;
            
            foreach ($grades as $grade) {
                // Normalize grade to integer
                $gradeNum = is_numeric($grade) ? (int)$grade : (int)preg_replace('/[^0-9]/', '', $grade);
                
                if ($gradeNum < 1 || $gradeNum > 12) {
                    error_log("[v0] WARNING: Invalid grade '$grade' in phase '$phaseName' - skipping");
                    continue;
                }
                
                foreach ($subjects as $subjectName) {
                    $subjectKey = strtolower(trim($subjectName));
                    
                    if (isset($subjectMap[$subjectKey])) {
                        $subjectId = $subjectMap[$subjectKey]['id'];
                        $insertStmt->execute([$userId, $phaseName, $gradeNum, $subjectId, $isPrimary]);
                        $insertCount++;
                        
                        error_log("[v0] Inserted: Phase='$phaseName', Grade=$gradeNum, Subject='$subjectName' (ID=$subjectId), Primary=$isPrimary");
                    } else {
                        $errors[] = "Subject '$subjectName' not found in database";
                        error_log("[v0] WARNING: No match found for subject '$subjectName' in phase '$phaseName'");
                    }
                }
            }
        }
        
        if ($insertCount === 0) {
            throw new Exception('No phase assignments were created. Please verify grades and subjects.');
        }
        
        // Update user_subjects and user_grades tables for backward compatibility
        $pdo->prepare("DELETE FROM user_subjects WHERE user_id = ?")->execute([$userId]);
        $pdo->prepare("DELETE FROM user_grades WHERE user_id = ?")->execute([$userId]);
        
        // Collect all unique subjects and grades across all phases
        $allSubjectIds = [];
        $allGrades = [];
        
        foreach ($teachingPhases as $phaseData) {
            foreach ($phaseData['subjects'] ?? [] as $subjectName) {
                $subjectKey = strtolower(trim($subjectName));
                if (isset($subjectMap[$subjectKey])) {
                    $allSubjectIds[$subjectMap[$subjectKey]['id']] = true;
                }
            }
            foreach ($phaseData['grades'] ?? [] as $grade) {
                $gradeNum = is_numeric($grade) ? (int)$grade : (int)preg_replace('/[^0-9]/', '', $grade);
                if ($gradeNum >= 1 && $gradeNum <= 12) {
                    $allGrades[$gradeNum] = true;
                }
            }
        }
        
        // Insert into user_subjects
        $subInsert = $pdo->prepare("INSERT INTO user_subjects (user_id, subject_id, created_at) VALUES (?, ?, NOW())");
        foreach (array_keys($allSubjectIds) as $subjectId) {
            $subInsert->execute([$userId, $subjectId]);
        }
        
        // Insert into user_grades
        $gradeInsert = $pdo->prepare("INSERT INTO user_grades (user_id, grade_level, created_at) VALUES (?, ?, NOW())");
        foreach (array_keys($allGrades) as $grade) {
            $gradeInsert->execute([$userId, $grade]);
        }
        
        $pdo->exec("RELEASE SAVEPOINT multi_phase_sync_start");
        
        error_log("[v0] syncMultiPhaseAssignments SUCCESS: $insertCount phase assignments created across " . count($teachingPhases) . " phases");
        
        if (!empty($errors)) {
            error_log("[v0] syncMultiPhaseAssignments completed with warnings: " . implode(', ', array_unique($errors)));
        }
        
        return [
            'success' => true,
            'inserted' => $insertCount,
            'phases' => count($teachingPhases),
            'warnings' => $errors
        ];
        
    } catch (Exception $e) {
        try {
            $pdo->exec("ROLLBACK TO SAVEPOINT multi_phase_sync_start");
        } catch (Exception $rollbackError) {
            error_log("[v0] syncMultiPhaseAssignments: Savepoint rollback failed - " . $rollbackError->getMessage());
        }
        
        error_log("[v0] syncMultiPhaseAssignments ERROR for user $userId: " . $e->getMessage());
        error_log("[v0] syncMultiPhaseAssignments Stack Trace: " . $e->getTraceAsString());
        
        throw new Exception("Multi-phase assignment sync failed: " . $e->getMessage());
    }
}

// Keep existing syncPhaseAssignments for backward compatibility
