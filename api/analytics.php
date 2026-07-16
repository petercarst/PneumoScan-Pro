<?php
// api/analytics.php
require_once '../config.php'; cors();
$u=auth();$p=perms((int)$u['id'],$u['role']);
need($p,'view_analytics');

$db=db();
$totals=$db->query("
    SELECT
      (SELECT COUNT(*) FROM patients)                                  AS total_patients,
      (SELECT COUNT(*) FROM scans)                                     AS total_scans,
      (SELECT COUNT(*) FROM ai_results)                                AS total_results,
      (SELECT COUNT(*) FROM ai_results WHERE severity_level='Severe')  AS severe,
      (SELECT COUNT(*) FROM ai_results WHERE severity_level='Moderate')AS moderate,
      (SELECT COUNT(*) FROM ai_results WHERE severity_level='Mild')    AS mild,
      (SELECT ROUND(AVG(confidence_level)*100,1) FROM ai_results)      AS avg_confidence,
      (SELECT ROUND(AVG(analysis_time_ms)/1000,2) FROM ai_results)     AS avg_time_sec,
      (SELECT COUNT(*) FROM reports)                                   AS total_reports,
      (SELECT COUNT(*) FROM referrals WHERE status='Pending')          AS pending_referrals,
      (SELECT COUNT(*) FROM ai_results WHERE reviewed_by IS NOT NULL)  AS reviewed_results
")->fetch();

// Monthly 6-month trend
$monthly=$db->query("
    SELECT DATE_FORMAT(created_at,'%b') AS month,
           COUNT(*) AS cases,
           SUM(severity_level='Severe')   AS severe,
           SUM(severity_level='Moderate') AS moderate,
           SUM(severity_level='Mild')     AS mild
    FROM ai_results
    WHERE created_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
    GROUP BY DATE_FORMAT(created_at,'%Y-%m'), DATE_FORMAT(created_at,'%b')
    ORDER BY MIN(created_at)
")->fetchAll();

// Pathogen frequency
$pathogens=$db->query("
    SELECT pathogen_suspected AS pathogen, pneumonia_type AS type,
           COUNT(*) AS cases,
           ROUND(AVG(pneumonia_severity_score)*100,1) AS avg_score
    FROM ai_results
    WHERE pathogen_suspected IS NOT NULL
    GROUP BY pathogen_suspected, pneumonia_type
    ORDER BY cases DESC LIMIT 10
")->fetchAll();

// Severity distribution
$severity_dist=$db->query("
    SELECT severity_level AS severity, pneumonia_type AS type,
           COUNT(*) AS cases,
           ROUND(AVG(confidence_level)*100,1) AS avg_conf
    FROM ai_results
    GROUP BY severity_level, pneumonia_type
    ORDER BY cases DESC
")->fetchAll();

out(200,[
    'totals'        => $totals,
    'monthly'       => $monthly,
    'pathogens'     => $pathogens,
    'severity_dist' => $severity_dist,
]);