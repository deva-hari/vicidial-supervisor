<?php
session_start();

// --- DATABASE CONFIGURATION (For Retrieval Only) ---
$db_host = 'localhost';
$db_user = 'cron';
$db_pass = '1234';
$db_name = 'asterisk';

function get_db_connection() {
    global $db_host, $db_user, $db_pass, $db_name;
    $mysqli = new mysqli($db_host, $db_user, $db_pass, $db_name);
    if ($mysqli->connect_errno) {
        return null; 
    }
    return $mysqli;
}

// --- API HELPER FUNCTIONS (For Updates) ---

function api_call($function, $data = [], $override_creds = null) {
    // If override credentials are provided, use them; otherwise check session
    if ($override_creds) {
        $api_user = $override_creds['user'];
        $api_pass = $override_creds['pass'];
        // For login validation, we might not have session URL yet, assume localhost if not set
        $base_url = isset($_SESSION['vici_url']) ? $_SESSION['vici_url'] : 'http://localhost';
    } else {
        if (!isset($_SESSION['vici_url']) || !isset($_SESSION['vici_user'])) {
            return ['error' => 'Session expired'];
        }
        $api_user = $_SESSION['vici_user'];
        $api_pass = $_SESSION['vici_pass'];
        $base_url = $_SESSION['vici_url'];
    }

    $url = rtrim($base_url, '/') . "/vicidial/non_agent_api.php";
    
    $params = [
        'source'   => 'SupervisorPanel',
        'user'     => $api_user,
        'pass'     => $api_pass,
        'function' => $function
    ];
    
    $params = array_merge($params, $data);
    $queryString = http_build_query($params);
    $fullUrl = $url . '?' . $queryString;

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $fullUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($httpCode !== 200) {
        return "HTTP Error: $httpCode | cURL Error: $curlError";
    }
    return $response;
}

function parse_pipe_response($response, $hasHeader = false) {
    if (is_array($response)) return $response;
    if (strpos($response, 'ERROR') !== false) {
        return ['error' => $response];
    }
    
    $lines = explode("\n", trim($response));
    $data = [];
    foreach ($lines as $line) {
        if (empty(trim($line))) continue;
        $data[] = explode("|", trim($line));
    }
    return $data;
}

// --- HANDLE DOWNLOADS (Before HTML Output) ---
if (isset($_GET['download_csv_list']) && isset($_SESSION['vici_user'])) {
    $mysqli = get_db_connection();
    if ($mysqli) {
        $lid = $mysqli->real_escape_string($_GET['download_csv_list']);
        
        // Requested specific columns for CSV with Masking
        $query = "SELECT list_id, lead_id, status, entry_date, modify_date, first_name, last_name, CONCAT('XXXXXX', RIGHT(phone_number, 4)) AS phone_number, called_since_last_reset, security_phrase FROM vicidial_list WHERE list_id = '$lid'";
        
        $result = $mysqli->query($query);
        
        if ($result) {
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="list_'.$lid.'_full_export.csv"');
            
            $fp = fopen('php://output', 'w');
            
            // Header Row
            fputcsv($fp, ['list_id', 'lead_id', 'status', 'entry_date', 'modify_date', 'first_name', 'last_name', 'phone_number', 'called_since_last_reset', 'security_phrase']);
            
            while ($row = $result->fetch_assoc()) {
                fputcsv($fp, $row);
            }
            
            fclose($fp);
            $result->free();
            $mysqli->close();
            exit;
        }
    }
    echo "Error generating CSV: Database connection failed or query error.";
    exit;
}


// --- HANDLE ACTIONS (POST) ---

$message = "";
$msgType = "info"; 

if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // Login Logic (Validation via moh_list + Diagnosis via user_details)
    if (isset($_POST['action']) && $_POST['action'] === 'login') {
        $login_user = $_POST['user'];
        $login_pass = $_POST['pass'];
        
        // 1. Attempt Login using moh_list (Requires Level 7+)
        $auth_resp = api_call('moh_list', [
            'source' => 'supervisor_auth'
        ], ['user' => $login_user, 'pass' => $login_pass]);

        if (strpos($auth_resp, 'ERROR') === false) {
            // SUCCESS - Credentials Valid & Level >= 7
            $_SESSION['vici_url']  = 'http://localhost';
            $_SESSION['vici_user'] = $login_user;
            $_SESSION['vici_pass'] = $login_pass;
            header("Location: " . $_SERVER['PHP_SELF']);
            exit;
        } else {
            // FAILED - DIAGNOSE WHY using Hardcoded Admin Credentials
            $diagnosis = "Login failed: Invalid Credentials or Permissions."; // Default fallback

            $admin_creds = ['user' => '6666', 'pass' => '1234'];
            $details_resp = api_call('user_details', [
                'agent_user' => $login_user,
                'header'     => 'NO' 
            ], $admin_creds);

            if (strpos($details_resp, 'ERROR') === false && strpos($details_resp, '|') !== false) {
                $parts = explode("|", trim($details_resp));
                
                if (count($parts) >= 5) {
                    $u_level  = intval($parts[3]);
                    $u_active = trim($parts[4]);

                    if ($u_active !== 'Y') {
                        $diagnosis = "Login Failed: User account is INACTIVE.";
                    } elseif ($u_level < 7) {
                        $diagnosis = "Login Failed: Insufficient User Level ($u_level). Must be 7+.";
                    } else {
                        $diagnosis = "Login Failed: Invalid Password.";
                    }
                }
            } elseif (strpos($details_resp, 'USER NOT FOUND') !== false) {
                $diagnosis = "Login Failed: User ID does not exist.";
            }

            $message = $diagnosis;
            $msgType = "error";
            session_destroy();
            $_SESSION = []; 
        }
    }

    if (isset($_SESSION['vici_user'])) {

        // Campaign Updates
        if (isset($_POST['action']) && $_POST['action'] === 'update_campaign') {
            $cid = $_POST['campaign_id'];
            $params = ['campaign_id' => $cid];
            
            if (isset($_POST['active'])) $params['active'] = $_POST['active'];
            if (isset($_POST['auto_dial_level'])) $params['auto_dial_level'] = $_POST['auto_dial_level'];
            if (isset($_POST['hopper_level'])) $params['hopper_level'] = $_POST['hopper_level'];
            if (isset($_POST['dial_method'])) $params['dial_method'] = $_POST['dial_method'];
            if (isset($_POST['reset_hopper']) && $_POST['reset_hopper'] == '1') $params['reset_hopper'] = 'Y';
            
            // Handle Dial Status Add/Remove
            if (!empty($_POST['dial_status_add'])) {
                $params['dial_status_add'] = strtoupper($_POST['dial_status_add']);
            }
            if (!empty($_POST['dial_status_remove'])) {
                $params['dial_status_remove'] = strtoupper($_POST['dial_status_remove']);
            }

            $resp = api_call('update_campaign', $params);

            if (is_string($resp) && strpos($resp, 'SUCCESS') !== false) {
                $message = "Campaign '$cid' updated successfully.";
                $msgType = "success";
            } else {
                $message = "Error updating campaign: " . (is_array($resp) ? $resp['error'] : $resp);
                $msgType = "error";
            }
        }

        // List Actions
        if (isset($_POST['action']) && $_POST['action'] === 'manage_list') {
            $lid = $_POST['list_id'];
            $sub_action = $_POST['sub_action'];
            
            if ($sub_action === 'reset') {
                $resp = api_call('update_list', ['list_id' => $lid, 'reset_list' => 'Y']);
                $message = (is_string($resp) && (strpos($resp, 'SUCCESS') !== false || strpos($resp, 'NOTICE') !== false)) ? "List $lid reset." : "Error: $resp";
            } elseif ($sub_action === 'clear') {
                $resp = api_call('update_list', ['list_id' => $lid, 'delete_leads' => 'Y']);
                $message = (is_string($resp) && (strpos($resp, 'SUCCESS') !== false || strpos($resp, 'NOTICE') !== false)) ? "Leads cleared from List $lid." : "Error: $resp";
            }
        }

        // Hopper Bulk Insert
        if (isset($_POST['action']) && $_POST['action'] === 'hopper_insert') {
            $leads = $_POST['lead_ids']; // Comma separated
            $priority = $_POST['hopper_priority'] ?? '0';
            $check_time = isset($_POST['hopper_local_call_time_check']) ? 'Y' : 'N';
        
            $params = [
                'lead_ids' => $leads,
                'hopper_priority' => $priority,
                'hopper_local_call_time_check' => $check_time
            ];
        
            $resp = api_call('hopper_bulk_insert', $params);
            
            if (strpos($resp, 'SUCCESS') !== false || strpos($resp, 'ADDED TO HOPPER') !== false) {
                 $message = "Hopper Insert Result: <br>" . nl2br(htmlspecialchars($resp));
                 $msgType = "success";
            } else {
                 $message = "Hopper Insert Failed: <br>" . nl2br(htmlspecialchars(is_array($resp) ? $resp['error'] : $resp));
                 $msgType = "error";
            }
        }

        // Remote Agent Update
        if (isset($_POST['action']) && $_POST['action'] === 'update_remote') {
            $raid = $_POST['agent_user'];
            $params = ['agent_user' => $raid];
            if (!empty($_POST['status'])) $params['status'] = $_POST['status'];
            if (!empty($_POST['lines'])) $params['number_of_lines'] = $_POST['lines'];
            
            $resp = api_call('update_remote_agent', $params);
            $message = (is_string($resp) && (strpos($resp, 'SUCCESS') !== false || strpos($resp, 'NOTICE') !== false)) ? "Remote Agent $raid updated." : "Error: $resp";
        }

        // Lead Upload
        if (isset($_POST['action']) && $_POST['action'] === 'upload_leads') {
            if (isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] == 0) {
                $lid = $_POST['list_id'];
                $handle = fopen($_FILES['csv_file']['tmp_name'], "r");
                $success_count = 0;
                $fail_count = 0;
                
                while (($data = fgetcsv($handle, 1000, ",")) !== FALSE) {
                    if (!is_numeric($data[0])) continue; 

                    $resp = api_call('add_lead', [
                        'phone_number' => $data[0],
                        'phone_code' => '1',
                        'list_id' => $lid,
                        'first_name' => $data[1] ?? '',
                        'last_name' => $data[2] ?? '',
                        'source' => 'PanelUpload'
                    ]);
                    
                    if (is_string($resp) && strpos($resp, 'SUCCESS') !== false) $success_count++;
                    else $fail_count++;
                }
                fclose($handle);
                $message = "Upload Complete. Success: $success_count, Failed: $fail_count";
                $msgType = "success";
            } else {
                $message = "File upload error.";
                $msgType = "error";
            }
        }
    }
}

// --- DATA FETCHING ---
$db_campaigns = [];
$db_remote_agents = [];
$db_lists = [];
$db_leads = [];
$db_lead_search_results = [];
$db_lead_detail = null;
$hopper_list = [];

$active_agents = [];
$camp_stats = []; // For structured dashboard stats
$inspect_agent_data = null; // For agent_status

$active_campaign_ids = []; 
$active_tab = isset($_GET['tab']) ? $_GET['tab'] : 'dashboard';
$db_error = "";

if (isset($_SESSION['vici_user'])) {
    
    // --- DASHBOARD DATA ---
    if ($active_tab == 'dashboard') {
        // 1. Logged In Agents (API: logged_in_agents)
        // Returns pipe delimited: user|campaign|session|status|lead|callerid|calls|name|group|level
        $agent_resp = api_call('logged_in_agents', ['stage' => 'pipe', 'header' => 'NO']);
        if (!isset($agent_resp['error']) && is_string($agent_resp) && strpos($agent_resp, 'NO LOGGED IN AGENTS') === false) {
            $active_agents = parse_pipe_response($agent_resp);
        }

        // 2. Campaign Stats (API: call_status_stats)
        // Returns: campaign|total|human|hourly_dump|status_dump
        $stats_resp = api_call('call_status_stats', ['campaigns' => '---ALL---']);
        if (!isset($stats_resp['error'])) {
            $raw_stats = parse_pipe_response($stats_resp);
            foreach ($raw_stats as $row) {
                // Parse Status Breakdown: "NP-4,TD-22"
                $status_breakdown = [];
                if (isset($row[4])) {
                    $status_pairs = explode(',', $row[4]);
                    foreach ($status_pairs as $pair) {
                        $p = explode('-', $pair);
                        if (count($p) == 2) {
                            $status_breakdown[$p[0]] = $p[1];
                        }
                    }
                }
                
                $camp_stats[] = [
                    'id' => $row[0] ?? 'Unknown',
                    'total' => $row[1] ?? 0,
                    'human' => $row[2] ?? 0,
                    'statuses' => $status_breakdown
                ];
            }
        }

        // 3. Inspect Specific Agent (API: agent_status)
        if (isset($_GET['inspect_agent'])) {
            $insp_user = $_GET['inspect_agent'];
            // Use stage=csv for easier parsing of key-value-like list or just flat CSV
            $insp_resp = api_call('agent_status', [
                'agent_user' => $insp_user,
                'stage' => 'csv',
                'header' => 'NO'
            ]);
            
            if (strpos($insp_resp, 'ERROR') === false) {
                // Response: status,call_id,lead_id,campaign,calls,name,group,level,pause,sub,phone,vendor...
                $inspect_agent_data = explode(',', trim($insp_resp));
            } else {
                $inspect_agent_data = ['error' => $insp_resp];
            }
        }
    }

    // 2. Database Retrieval
    $mysqli = get_db_connection();
    if ($mysqli) {
        
        // Fetch Campaigns
        $camp_query = "SELECT campaign_id, campaign_name, active, auto_dial_level, hopper_level, dial_method, dial_statuses FROM vicidial_campaigns ORDER BY campaign_id";
        if ($res = $mysqli->query($camp_query)) {
            while ($row = $res->fetch_assoc()) {
                $db_campaigns[] = $row;
                if ($row['active'] === 'Y') {
                    $active_campaign_ids[] = $row['campaign_id'];
                }
            }
            $res->free();
        }

        // Fetch Remote Agents
        $ra_query = "SELECT user_start, number_of_lines, status, campaign_id FROM vicidial_remote_agents ORDER BY user_start";
        if ($res = $mysqli->query($ra_query)) {
            while ($row = $res->fetch_assoc()) {
                $db_remote_agents[] = $row;
            }
            $res->free();
        }
        
        // Fetch Lists
        $list_query = "SELECT list_id, list_name, campaign_id, active FROM vicidial_lists ORDER BY list_id";
        if ($res = $mysqli->query($list_query)) {
            while ($row = $res->fetch_assoc()) {
                $db_lists[] = $row;
            }
            $res->free();
        }
        
        // Fetch Leads for List View (Specific Columns, Limit 50)
        if ($active_tab === 'lists' && isset($_GET['view_list'])) {
            $view_lid = $mysqli->real_escape_string($_GET['view_list']);
            // Added phone masking: CONCAT('XXXXXX', RIGHT(phone_number, 4))
            $leads_query = "SELECT list_id, lead_id, status, entry_date, modify_date, first_name, last_name, CONCAT('XXXXXX', RIGHT(phone_number, 4)) AS phone_number, called_since_last_reset, security_phrase FROM vicidial_list WHERE list_id = '$view_lid' ORDER BY entry_date DESC LIMIT 50";
            if ($res = $mysqli->query($leads_query)) {
                while ($row = $res->fetch_assoc()) {
                    $db_leads[] = $row;
                }
                $res->free();
            }
        }
        
        // --- LEAD SEARCH TAB LOGIC ---
        if ($active_tab === 'lead_search') {
            
            // 1. Lead All Info (By Lead ID)
            if (isset($_GET['search_lead_id']) && !empty($_GET['search_lead_id'])) {
                $s_lid = $mysqli->real_escape_string($_GET['search_lead_id']);
                // Specific fields with masked phone
                $detail_query = "SELECT lead_id, entry_date, modify_date, status, user, vendor_lead_code, source_id, list_id, gmt_offset_now, called_since_last_reset, phone_code, CONCAT('XXXXXX', RIGHT(phone_number, 4)) AS phone_number, title, first_name, middle_initial, last_name, address1, address2, address3, city, state, province, postal_code, country_code, gender, date_of_birth, alt_phone, email, security_phrase, comments, called_count, last_local_call_time, rank, owner, entry_list_id FROM vicidial_list WHERE lead_id = '$s_lid' LIMIT 1";
                if ($res = $mysqli->query($detail_query)) {
                    $db_lead_detail = $res->fetch_assoc();
                    $res->free();
                }
            }
            
            // 2. Phone Search
            elseif (isset($_GET['search_phone']) && !empty($_GET['search_phone'])) {
                $s_phone = $mysqli->real_escape_string($_GET['search_phone']);
                // Masked phone in result
                $search_query = "SELECT lead_id, CONCAT('XXXXXX', RIGHT(phone_number, 4)) AS phone_number, first_name, last_name, status, list_id FROM vicidial_list WHERE phone_number LIKE '%$s_phone%' LIMIT 100";
                if ($res = $mysqli->query($search_query)) {
                    while ($row = $res->fetch_assoc()) {
                        $db_lead_search_results[] = $row;
                    }
                    $res->free();
                }
            }
            
            // 3. Status/Date Search
            elseif (isset($_GET['search_status']) && !empty($_GET['search_status'])) {
                $s_status = $mysqli->real_escape_string($_GET['search_status']);
                $s_date = $mysqli->real_escape_string($_GET['search_date']); // Expect YYYY-MM-DD
                
                // Using last_local_call_time for date filter, masked phone
                $search_query = "SELECT lead_id, CONCAT('XXXXXX', RIGHT(phone_number, 4)) AS phone_number, first_name, last_name, status, list_id, last_local_call_time FROM vicidial_list WHERE status = '$s_status'";
                if (!empty($s_date)) {
                    $search_query .= " AND last_local_call_time >= '$s_date 00:00:00' AND last_local_call_time <= '$s_date 23:59:59'";
                }
                $search_query .= " LIMIT 100";
                
                if ($res = $mysqli->query($search_query)) {
                    while ($row = $res->fetch_assoc()) {
                        $db_lead_search_results[] = $row;
                    }
                    $res->free();
                }
            }
        }
        
        $mysqli->close();
    } else {
        $db_error = "Database connection failed. Data may be incomplete.";
    }
    
    // --- HOPPER LIST (API Only) ---
    if ($active_tab === 'campaigns' && isset($_GET['view_hopper'])) {
        $hc_id = $_GET['view_hopper'];
        $hopper_resp = api_call('hopper_list', [
            'campaign_id' => $hc_id,
            'stage' => 'csv', 
            'header' => 'NO'
        ]);
        
        if (strpos($hopper_resp, 'ERROR') === false) {
            $lines = explode("\n", trim($hopper_resp));
            $count = 0;
            foreach ($lines as $line) {
                if (empty(trim($line))) continue;
                if ($count >= 50) break; 
                $cols = explode(",", $line); 
                // Mask Phone Number (Index 4)
                if (isset($cols[4])) {
                    $cols[4] = "XXXXXX" . substr($cols[4], -4);
                }
                $hopper_list[] = $cols;
                $count++;
            }
        } else {
            $hopper_error = is_array($hopper_resp) ? $hopper_resp['error'] : $hopper_resp;
        }
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Vicidial Supervisor Panel</title>
    <style>
        :root {
            --bg-color: #1a1a2e;
            --card-bg: #16213e;
            --text-color: #e94560;
            --text-sec: #b2b2b2;
            --accent: #0f3460;
            --btn-bg: #e94560;
            --btn-hover: #c72c41;
        }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: var(--bg-color);
            color: var(--text-sec);
            margin: 0;
            padding: 0;
        }
        /* Login Form */
        .login-container {
            width: 100%;
            height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
        }
        .login-box {
            background: var(--card-bg);
            padding: 2rem;
            border-radius: 8px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.5);
            width: 350px;
        }
        .login-box h2 { color: var(--text-color); margin-top: 0; text-align: center; }
        .login-box small { display: block; text-align: center; margin-bottom: 15px; color: var(--text-sec); }
        
        /* Layout */
        .navbar {
            background-color: var(--card-bg);
            padding: 1rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 2px solid var(--accent);
        }
        .navbar h1 { margin: 0; color: var(--text-color); font-size: 1.5rem; }
        .nav-links a {
            color: var(--text-sec);
            text-decoration: none;
            margin-left: 1rem;
            padding: 0.5rem 1rem;
            border-radius: 4px;
            transition: background 0.3s;
        }
        .nav-links a:hover, .nav-links a.active {
            background-color: var(--accent);
            color: #fff;
        }
        
        .container { padding: 2rem; max-width: 1200px; margin: 0 auto; }
        
        /* Cards & Tables */
        .card {
            background: var(--card-bg);
            border-radius: 8px;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 2px 10px rgba(0,0,0,0.2);
        }
        .card h3 { color: #fff; margin-top: 0; border-bottom: 1px solid var(--accent); padding-bottom: 0.5rem; }
        
        table { width: 100%; border-collapse: collapse; margin-top: 1rem; }
        th, td { padding: 0.75rem; text-align: left; border-bottom: 1px solid var(--accent); }
        th { color: var(--text-color); font-weight: 600; }
        tr:hover { background-color: rgba(255,255,255,0.05); }
        
        input, select, textarea {
            width: 100%;
            padding: 0.5rem;
            margin-bottom: 1rem;
            background: var(--bg-color);
            border: 1px solid var(--accent);
            color: #fff;
            border-radius: 4px;
            box-sizing: border-box;
            font-family: inherit;
        }
        button {
            background-color: var(--btn-bg);
            color: white;
            border: none;
            padding: 0.5rem 1rem;
            border-radius: 4px;
            cursor: pointer;
            font-weight: bold;
        }
        button:hover { background-color: var(--btn-hover); }
        .btn-small { padding: 0.25rem 0.5rem; font-size: 0.8rem; }
        .btn-secondary { background-color: var(--accent); }
        /* Outline button style */
        .btn-outline {
            background-color: transparent;
            border: 1px solid #fff;
            color: #fff;
        }
        .btn-outline:hover {
            background-color: rgba(255,255,255,0.1);
        }
        
        .alert { padding: 1rem; margin-bottom: 1rem; border-radius: 4px; color: #fff; }
        .alert-error { background-color: #c72c41; }
        .alert-success { background-color: #2cc76f; color: #000; }
        
        .flex-row { display: flex; gap: 1rem; flex-wrap: wrap; }
        .col { flex: 1; min-width: 300px; }
        .status-tag { background: #333; padding: 2px 6px; border-radius: 4px; font-size: 0.75em; margin-right: 4px; display:inline-block; margin-bottom:2px;}
        
        .detail-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 1rem; }
        .detail-item strong { display: block; color: var(--text-color); font-size: 0.8em; }
        .detail-item span { color: #fff; }
        
        .stat-number { font-size: 1.5rem; font-weight: bold; color: #fff; }
        .stat-label { font-size: 0.8rem; color: #aaa; }
    </style>
</head>
<body>

<?php if (!isset($_SESSION['vici_user'])): ?>
    <div class="login-container">
        <div class="login-box">
            <h2>Supervisor Login</h2>
            <?php if ($message) echo "<div class='alert alert-$msgType'>$message</div>"; ?>
            <form method="POST">
                <input type="hidden" name="action" value="login">
                <label>API User</label>
                <input type="text" name="user" required>
                <label>API Password</label>
                <input type="password" name="pass" required>
                <button type="submit" style="width:100%">Connect</button>
            </form>
        </div>
    </div>
<?php else: ?>

    <nav class="navbar">
        <h1>Vicidial Panel</h1>
        <div class="nav-links">
            <a href="?tab=dashboard" class="<?= $active_tab=='dashboard'?'active':'' ?>">Dashboard</a>
            <a href="?tab=campaigns" class="<?= $active_tab=='campaigns'?'active':'' ?>">Campaigns</a>
            <a href="?tab=lists" class="<?= $active_tab=='lists'?'active':'' ?>">Lists</a>
            <a href="?tab=lead_search" class="<?= $active_tab=='lead_search'?'active':'' ?>">Lead Search</a>
            <a href="?tab=hopper_insert" class="<?= $active_tab=='hopper_insert'?'active':'' ?>">Manual Hopper</a>
            <a href="?tab=remote" class="<?= $active_tab=='remote'?'active':'' ?>">Remote Agents</a>
            <a href="?logout=true" style="color:#e94560;">Logout</a>
        </div>
    </nav>

    <div class="container">
        <?php if ($message) echo "<div class='alert alert-$msgType'>$message</div>"; ?>
        <?php if ($db_error) echo "<div class='alert alert-error'>$db_error</div>"; ?>

        <!-- DASHBOARD TAB -->
        <?php if ($active_tab == 'dashboard'): ?>
            <!-- Agent Detail Modal/Card if requested -->
            <?php if ($inspect_agent_data): ?>
                <div class="card" style="border: 1px solid var(--text-color);">
                    <div style="display:flex; justify-content:space-between;">
                        <h3>Agent Live Status: <?= isset($inspect_agent_data[5]) ? htmlspecialchars($inspect_agent_data[5]) : $_GET['inspect_agent'] ?></h3>
                        <a href="?tab=dashboard" style="color:#fff; text-decoration:none;">X Close</a>
                    </div>
                    <?php if (isset($inspect_agent_data['error'])): ?>
                        <p class="alert-error"><?= $inspect_agent_data['error'] ?></p>
                    <?php else: ?>
                        <!-- status,call_id,lead_id,campaign,calls,name,group,level,pause,sub,phone,vendor,session,ip -->
                        <div class="detail-grid">
                            <div class="detail-item"><strong>Status</strong> <span><?= $inspect_agent_data[0] ?></span></div>
                            <div class="detail-item"><strong>Campaign</strong> <span><?= $inspect_agent_data[3] ?></span></div>
                            <div class="detail-item"><strong>Session</strong> <span><?= $inspect_agent_data[12] ?></span></div>
                            <div class="detail-item"><strong>Calls Today</strong> <span><?= $inspect_agent_data[4] ?></span></div>
                            <div class="detail-item"><strong>Lead ID</strong> <span><?= $inspect_agent_data[2] ?></span></div>
                            <div class="detail-item"><strong>Phone</strong> <span>XXXXXX<?= substr($inspect_agent_data[10], -4) ?></span></div>
                            <div class="detail-item"><strong>Pause Code</strong> <span><?= $inspect_agent_data[8] ?></span></div>
                            <div class="detail-item"><strong>Sub Status</strong> <span><?= $inspect_agent_data[9] ?></span></div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- Campaign Stats -->
            <h3>Campaign Performance</h3>
            <div class="flex-row">
                <?php if (empty($camp_stats)): ?>
                    <p>No campaign activity found.</p>
                <?php else: ?>
                    <?php foreach($camp_stats as $cstat): ?>
                        <div class="card col" style="min-width: 250px;">
                            <h4 style="margin-top:0; color:var(--text-color)"><?= $cstat['id'] ?></h4>
                            <div style="display:flex; justify-content:space-around; margin-bottom:1rem;">
                                <div style="text-align:center;">
                                    <div class="stat-number"><?= $cstat['total'] ?></div>
                                    <div class="stat-label">Total Calls</div>
                                </div>
                                <div style="text-align:center;">
                                    <div class="stat-number"><?= $cstat['human'] ?></div>
                                    <div class="stat-label">Human Ans</div>
                                </div>
                            </div>
                            <div style="font-size:0.8rem; border-top:1px solid #333; padding-top:0.5rem;">
                                <strong>Dispositions:</strong><br>
                                <?php 
                                    $count = 0;
                                    foreach($cstat['statuses'] as $k => $v) {
                                        echo "<span class='status-tag'>$k: $v</span>";
                                        $count++;
                                        if($count > 10) { echo "..."; break; } // Limit display
                                    }
                                    if(empty($cstat['statuses'])) echo "<span style='color:#555'>No calls yet</span>";
                                ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <!-- Active Agents -->
            <h3>Active Agents</h3>
            <div class="card">
                <?php if (empty($active_agents)): ?>
                    <p>No agents logged in.</p>
                <?php else: ?>
                    <table>
                        <thead><tr><th>User</th><th>Name</th><th>Campaign</th><th>Status</th><th>Calls</th><th>Group</th><th>Action</th></tr></thead>
                        <tbody>
                            <?php foreach($active_agents as $agent): ?>
                                <!-- user|campaign|session|status|lead|callerid|calls|name|group|level -->
                                <tr>
                                    <td><?= htmlspecialchars($agent[0] ?? '') ?></td>
                                    <td><?= htmlspecialchars($agent[7] ?? '') ?></td>
                                    <td><?= htmlspecialchars($agent[1] ?? '') ?></td>
                                    <td>
                                        <span style="color: <?= ($agent[3] == 'INCALL') ? '#2cc76f' : (($agent[3] == 'PAUSED') ? '#e94560' : '#fff') ?>">
                                            <?= htmlspecialchars($agent[3] ?? '') ?>
                                        </span>
                                    </td>
                                    <td><?= htmlspecialchars($agent[6] ?? '') ?></td>
                                    <td><?= htmlspecialchars($agent[8] ?? '') ?></td>
                                    <td>
                                        <a href="?tab=dashboard&inspect_agent=<?= $agent[0] ?>" class="btn-small btn-outline" style="text-decoration:none;">Live Status</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

        <!-- CAMPAIGNS TAB -->
        <?php elseif ($active_tab == 'campaigns'): ?>
            <div class="card">
                <h3>Campaign Management</h3>
                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Name</th>
                                <th>Active</th>
                                <th>Dial Settings</th>
                                <th>Hopper</th>
                                <th>Dial Statuses</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($db_campaigns as $camp): ?>
                                <tr>
                                    <form method="POST">
                                    <input type="hidden" name="action" value="update_campaign">
                                    <input type="hidden" name="campaign_id" value="<?= htmlspecialchars($camp['campaign_id']) ?>">
                                    
                                    <td><?= htmlspecialchars($camp['campaign_id']) ?></td>
                                    <td style="font-size:0.9em;"><?= htmlspecialchars($camp['campaign_name']) ?></td>
                                    
                                    <td>
                                        <select name="active" onchange="this.form.submit()" style="margin:0; width:60px; padding:2px;">
                                            <option value="Y" <?= $camp['active']=='Y'?'selected':'' ?>>Y</option>
                                            <option value="N" <?= $camp['active']=='N'?'selected':'' ?>>N</option>
                                        </select>
                                    </td>
                                    
                                    <td>
                                        <small>Method</small><br>
                                        <select name="dial_method" style="margin:0; width:100px; padding:2px; font-size:0.8em">
                                            <option value="MANUAL" <?= $camp['dial_method']=='MANUAL'?'selected':'' ?>>MANUAL</option>
                                            <option value="RATIO" <?= $camp['dial_method']=='RATIO'?'selected':'' ?>>RATIO</option>
                                            <option value="ADAPT_HARD_LIMIT" <?= $camp['dial_method']=='ADAPT_HARD_LIMIT'?'selected':'' ?>>ADAPT_HARD</option>
                                            <option value="ADAPT_TAPERED" <?= $camp['dial_method']=='ADAPT_TAPERED'?'selected':'' ?>>ADAPT_TAPER</option>
                                        </select>
                                        <br><small>Level</small><br>
                                        <input type="number" name="auto_dial_level" value="<?= $camp['auto_dial_level'] ?>" style="width:50px; margin:0;" step="0.1">
                                    </td>
                                    
                                    <td>
                                        <input type="number" name="hopper_level" value="<?= $camp['hopper_level'] ?>" style="width:50px; margin:0;">
                                        <br>
                                        <button type="submit" name="reset_hopper" value="1" class="btn-small btn-secondary" title="Reset Hopper">&#8635; Reset</button>
                                    </td>
                                    
                                    <td>
                                        <div style="font-size:0.8em; color:#aaa; max-width:200px; word-wrap:break-word; margin-bottom:5px;">
                                            <?= htmlspecialchars($camp['dial_statuses']) ?>
                                        </div>
                                        <input type="text" name="dial_status_add" placeholder="+ Add" style="width:60px; margin:0; font-size:0.8em">
                                        <input type="text" name="dial_status_remove" placeholder="- Rem" style="width:60px; margin:0; font-size:0.8em">
                                    </td>
                                    
                                    <td>
                                        <button type="submit" class="btn-small" style="margin-bottom:2px">Update</button>
                                        <a href="?tab=campaigns&view_hopper=<?= htmlspecialchars($camp['campaign_id']) ?>" class="btn-small btn-outline" style="text-decoration:none; display:inline-block; font-size:0.7em;">View Hopper</a>
                                    </td>
                                    </form>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            
            <!-- HOPPER LIST VIEW -->
            <?php if(isset($_GET['view_hopper'])): ?>
                <div class="card">
                    <h3>Hopper List: <?= htmlspecialchars($_GET['view_hopper']) ?> (Top 50)</h3>
                    <?php if(!empty($hopper_list)): ?>
                        <div style="overflow-x:auto;">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Order</th><th>Priority</th><th>Lead ID</th><th>Phone</th><th>State</th><th>Status</th><th>Source</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($hopper_list as $h_row): ?>
                                        <!-- order,prio,lead_id,list,phone,code,state,status... -->
                                        <tr>
                                            <td><?= $h_row[0] ?? '' ?></td>
                                            <td><?= $h_row[1] ?? '' ?></td>
                                            <td><a href="?tab=lead_search&search_lead_id=<?= $h_row[2] ?? '' ?>" style="color:#e94560"><?= $h_row[2] ?? '' ?></a></td>
                                            <td><?= $h_row[4] ?? '' ?></td>
                                            <td><?= $h_row[6] ?? '' ?></td>
                                            <td><?= $h_row[7] ?? '' ?></td>
                                            <td><?= $h_row[12] ?? '' ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <p><?= isset($hopper_error) ? htmlspecialchars($hopper_error) : "No leads in hopper for this campaign." ?></p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

        <!-- LISTS TAB -->
        <?php elseif ($active_tab == 'lists'): ?>
            <div class="flex-row">
                <!-- Available Lists -->
                <div class="col card" style="flex:2;">
                    <h3>Available Lists</h3>
                    <div style="max-height: 400px; overflow-y: auto;">
                        <table>
                            <thead><tr><th>ID</th><th>Name</th><th>Camp</th><th>Active</th><th>Action</th></tr></thead>
                            <tbody>
                                <?php foreach($db_lists as $list): ?>
                                    <tr>
                                        <td><?= $list['list_id'] ?></td>
                                        <td><?= htmlspecialchars($list['list_name']) ?></td>
                                        <td><?= htmlspecialchars($list['campaign_id']) ?></td>
                                        <td><?= $list['active'] ?></td>
                                        <td>
                                            <a href="?tab=lists&view_list=<?= $list['list_id'] ?>" class="btn-small btn-secondary" style="text-decoration:none; Color:White">View Leads</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Actions / Upload -->
                <div class="col card" style="flex:1;">
                    <h3>Manage List</h3>
                    <form method="POST">
                        <input type="hidden" name="action" value="manage_list">
                        <label>List ID</label>
                        <input type="text" name="list_id" required value="<?= isset($_GET['view_list']) ? $_GET['view_list'] : '' ?>" placeholder="e.g. 1001">
                        <div style="margin-top:1rem;">
                            <button type="submit" name="sub_action" value="reset" onclick="return confirm('Reset all leads called status?');" class="btn-secondary">Reset List</button>
                            <button type="submit" name="sub_action" value="clear" onclick="return confirm('Delete all leads?');">Clear Leads</button>
                        </div>
                    </form>
                    <hr>
                    <h3>Upload CSV(Fname, Lname, Phone)</h3>
                    <form method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="upload_leads">
                        <label>Target List ID</label>
                        <input type="text" name="list_id" required value="<?= isset($_GET['view_list']) ? $_GET['view_list'] : '' ?>">
                        <input type="file" name="csv_file" required accept=".csv">
                        <button type="submit">Upload Leads</button>
                    </form>
                </div>
            </div>
            
            <!-- Lead Preview (DB Retrieval) -->
            <?php if (!empty($db_leads)): ?>
            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <h3>Leads: <?= htmlspecialchars($_GET['view_list']) ?> (Preview)</h3>
                    <form method="GET" action="">
                        <!-- Preserve session or state not needed as GET handles new request -->
                        <input type="hidden" name="download_csv_list" value="<?= htmlspecialchars($_GET['view_list']) ?>">
                        <button type="submit" class="btn-secondary">Download Full CSV (No Limit)</button>
                    </form>
                </div>
                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>Lead ID</th><th>Phone</th><th>Status</th><th>First Name</th><th>Last Name</th><th>Entry Date</th><th>Last Call Date</th><th>Survey Answer</th><th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($db_leads as $lead): ?>
                                <tr>
                                    <td><a href="?tab=lead_search&search_lead_id=<?= $lead['lead_id'] ?>" style="color:#e94560"><?= $lead['lead_id'] ?></a></td>
                                    <td><?= htmlspecialchars($lead['phone_number']) ?></td>
                                    <td><?= htmlspecialchars($lead['status']) ?></td>
                                    <td><?= htmlspecialchars($lead['first_name']) ?></td>
                                    <td><?= htmlspecialchars($lead['last_name']) ?></td>
                                    <td><?= $lead['entry_date'] ?></td>
                                    <td><?= $lead['called_since_last_reset'] ?></td>
                                    <td><?= htmlspecialchars($lead['security_phrase']) ?></td>
                                    <td>
                                        <a href="?tab=hopper_insert&prefill_lead=<?= $lead['lead_id'] ?>" class="btn-small btn-outline" style="text-decoration:none;">Add to Hopper</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php elseif (isset($_GET['view_list'])): ?>
            <div class="card"><p>No leads found in list <?= htmlspecialchars($_GET['view_list']) ?></p></div>
            <?php endif; ?>

        <!-- LEAD SEARCH TAB -->
        <?php elseif ($active_tab == 'lead_search'): ?>
            <div class="card">
                <h3>Lead Search Tools</h3>
                <div class="flex-row">
                    <!-- Search by Phone -->
                    <div class="col" style="background: rgba(255,255,255,0.05); padding:1rem; border-radius:5px;">
                        <h4>Search by Phone</h4>
                        <form method="GET">
                            <input type="hidden" name="tab" value="lead_search">
                            <input type="text" name="search_phone" placeholder="Phone Number" required>
                            <button type="submit" class="btn-small">Search</button>
                        </form>
                    </div>
                    
                    <!-- Search by Status -->
                    <div class="col" style="background: rgba(255,255,255,0.05); padding:1rem; border-radius:5px;">
                        <h4>Search by Status & Last Call Date</h4>
                        <form method="GET">
                            <input type="hidden" name="tab" value="lead_search">
                            <input type="text" name="search_status" placeholder="Status (e.g. NEW)" required>
                            <input type="date" name="search_date" placeholder="Call Date">
                            <button type="submit" class="btn-small">Search</button>
                        </form>
                    </div>
                    
                    <!-- Lookup Lead ID -->
                    <div class="col" style="background: rgba(255,255,255,0.05); padding:1rem; border-radius:5px;">
                        <h4>Lead ID Lookup (All Info)</h4>
                        <form method="GET">
                            <input type="hidden" name="tab" value="lead_search">
                            <input type="text" name="search_lead_id" placeholder="Lead ID" required>
                            <button type="submit" class="btn-small">Get Info</button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- Search Results (List) -->
            <?php if (!empty($db_lead_search_results)): ?>
                <div class="card">
                    <h3>Search Results</h3>
                    <table>
                        <thead><tr><th>Lead ID</th><th>Phone</th><th>First</th><th>Last</th><th>Status</th><th>List</th><th>Last Call</th></tr></thead>
                        <tbody>
                            <?php foreach($db_lead_search_results as $res): ?>
                                <tr>
                                    <td><a href="?tab=lead_search&search_lead_id=<?= $res['lead_id'] ?>" style="color:#e94560"><?= $res['lead_id'] ?></a></td>
                                    <td><?= htmlspecialchars($res['phone_number']) ?></td>
                                    <td><?= htmlspecialchars($res['first_name']) ?></td>
                                    <td><?= htmlspecialchars($res['last_name']) ?></td>
                                    <td><?= htmlspecialchars($res['status']) ?></td>
                                    <td><?= htmlspecialchars($res['list_id']) ?></td>
                                    <td><?= htmlspecialchars($res['last_local_call_time'] ?? '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <!-- Lead Detail View (All Info) -->
            <?php if ($db_lead_detail): ?>
                <div class="card">
                    <div style="display:flex; justify-content:space-between; align-items:center;">
                        <h3>Lead Details: ID- <?= $db_lead_detail['lead_id'] ?></h3>
                        <a href="?tab=hopper_insert&prefill_lead=<?= $db_lead_detail['lead_id'] ?>" class="btn-outline" style="text-decoration:none; padding:5px 10px; font-size:0.8rem;">Add to Hopper</a>
                    </div>
                    <div class="detail-grid">
                        <?php foreach($db_lead_detail as $key => $val): ?>
                            <div class="detail-item">
                                <strong><?= strtoupper(str_replace('_', ' ', $key)) ?></strong>
                                <span><?= htmlspecialchars($val) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

        <!-- MANUAL HOPPER INSERT TAB -->
        <?php elseif ($active_tab == 'hopper_insert'): ?>
            <div class="card" style="max-width: 600px; margin: 0 auto;">
                <h3>Manual Hopper Insert</h3>
                <p class="text-sec" style="font-size:0.9em">Insert specific leads into the hopper immediately. The campaign is automatically determined by the Lead's List ID.</p>
                
                <form method="POST">
                    <input type="hidden" name="action" value="hopper_insert">
                    
                    <label>Lead IDs (Comma separated)</label>
                    <textarea name="lead_ids" required rows="3" placeholder="e.g. 1001,1002,1003"><?= isset($_GET['prefill_lead']) ? htmlspecialchars($_GET['prefill_lead']) : '' ?></textarea>
                    
                    <div class="flex-row" style="margin-top:1rem;">
                        <div class="col">
                            <label>Priority (99 to -99)</label>
                            <input type="number" name="hopper_priority" value="99" max="99" min="-99">
                        </div>
                        <div class="col">
                            <label>Check Local Call Time?</label>
                            <select name="hopper_local_call_time_check">
                                <option value="N">No</option>
                                <option value="Y">Yes</option>
                            </select>
                        </div>
                    </div>
                    
                    <button type="submit" style="margin-top:1rem;">Insert Into Hopper</button>
                </form>
            </div>

        <!-- REMOTE AGENTS TAB -->
        <?php elseif ($active_tab == 'remote'): ?>
            <div class="card">
                <h3>Remote Agents</h3>
                <table>
                    <thead>
                        <tr>
                            <th>User Start</th>
                            <th>Campaign</th>
                            <th>Lines</th>
                            <th>Status</th>
                            <th>Update</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($db_remote_agents as $remote): ?>
                            <tr>
                                <form method="POST">
                                <input type="hidden" name="action" value="update_remote">
                                <input type="hidden" name="agent_user" value="<?= htmlspecialchars($remote['user_start']) ?>">
                                
                                <td><?= htmlspecialchars($remote['user_start']) ?></td>
                                <td><?= htmlspecialchars($remote['campaign_id']) ?></td>
                                <td>
                                    <input type="number" name="lines" value="<?= htmlspecialchars($remote['number_of_lines']) ?>" style="width:60px; margin:0;">
                                </td>
                                <td>
                                    <select name="status" style="margin:0; width:auto; padding:2px;">
                                        <option value="ACTIVE" <?= $remote['status']=='ACTIVE'?'selected':'' ?>>ACTIVE</option>
                                        <option value="INACTIVE" <?= $remote['status']=='INACTIVE'?'selected':'' ?>>INACTIVE</option>
                                    </select>
                                </td>
                                <td>
                                    <button type="submit" class="btn-small">Save</button>
                                </td>
                                </form>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

<?php endif; ?>

</body>
</html>