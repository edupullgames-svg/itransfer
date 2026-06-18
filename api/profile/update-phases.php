<?php
/**
 * Update Multi-Phase Teaching Configuration
 * Allows teachers to select multiple teaching phases with subjects/grades for each
 */
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/Auth.php';

header('Content-Type: application/json');

if (!Auth::check()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$userId = Auth::id();

try {
    // Get input
    $input = json_decode(file_get_contents('php://input'), true);
    
    $primaryPhase = $input['primary_phase'] ?? null;
    $teachingPhases = $input['teaching_phases'] ?? [];
    
    $validPhases = ['junior-primary', 'upper-primary', 'junior-secondary', 'senior-secondary'];
    
    foreach ($teachingPhases as $phase => $data) {
        if (!in_array($phase, $validPhases)) {
            throw new Exception("Invalid teaching phase: $phase");
        }
        
        if (!isset($data['subjects']) || !isset($data['grades'])) {
            throw new Exception("Each phase must have subjects and grades");
        }
    }
    
    $pdo->beginTransaction();
    
    $stmt = $pdo->prepare("SELECT id FROM profiles WHERE user_id = ?");
    $stmt->execute([$userId]);
    if (!$stmt->fetch()) {
        $stmt = $pdo->prepare("INSERT INTO profiles (user_id, created_at) VALUES (?, NOW())");
        $stmt->execute([$userId]);
    }
    
    $stmt = $pdo->prepare("
        UPDATE profiles 
        SET teaching_phases = ?,
            primary_teaching_phase = ?,
            teaching_phase = ?,
            updated_at = NOW()
        WHERE user_id = ?
    ");
    
    $teachingPhasesJson = json_encode($teachingPhases);
    $stmt->execute([$teachingPhasesJson, $primaryPhase, $primaryPhase, $userId]);
    
    $allSubjects = [];
    $allGrades = [];
    
    foreach ($teachingPhases as $phaseData) {
        if (isset($phaseData['subjects']) && is_array($phaseData['subjects'])) {
            $allSubjects = array_merge($allSubjects, $phaseData['subjects']);
        }
        if (isset($phaseData['grades']) && is_array($phaseData['grades'])) {
            $allGrades = array_merge($allGrades, $phaseData['grades']);
        }
    }
    
    $allSubjects = array_unique($allSubjects);
    $allGrades = array_unique($allGrades);
    
    $stmt = $pdo->prepare("
        UPDATE profiles 
        SET subjects_taught = ?,
            grades_taught = ?
        WHERE user_id = ?
    ");
    $stmt->execute([
        implode(', ', $allSubjects),
        implode(', ', $allGrades),
        $userId
    ]);
    
    $pdo->commit();
    
    echo json_encode([
        'success' => true,
        'message' => 'Teaching phases updated successfully',
        'phases' => $teachingPhases,
        'primary_phase' => $primaryPhase
    ]);
    
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("[v0] Update phases error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
