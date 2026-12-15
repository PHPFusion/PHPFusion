<?php

use PHPFusion\Rest\Router;
require_once __DIR__."/maincore.php";
require_once INCLUDES."api_autoloader.php";

// 1. Identify the method itself first.
$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET') {
	// If api.php is supposed to handle GET methods, then we first need to drop everything that is not GET.
	http_response_code(500);
	echo json_encode(["error" => $e->getMessage()]);
}

// 2. Identify Route & Method
$route = isset($_GET['route']) ? '/'.trim($_GET['route'], '/') : '/';

// 3. Load the Route Switchboard (The firewall logic)
if (file_exists(INCLUDES . "route_include.php")) {
	require_once INCLUDES . "route_include.php";
}

// 4. Dispatch to the Controller
try {
	
	$response = Router::dispatch($method, $route);
	// Send the correct header
	header('Content-Type: application/json');
	// Echo the JSON encoded response
	echo json_encode($response);
	
} catch (\Exception $e) {
	http_response_code(500);
	echo json_encode(["error" => $e->getMessage()]);
}
