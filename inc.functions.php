<?php

/**
 * @param AssocArray $query
 */
function get_url( string $path, array $query = array() ) : string {
	$query = $query ? '?' . http_build_query($query) : '';
	$fragment = '';
	if (count($x = explode('#', $path, 2)) > 1) {
		$path = $x[0];
		$fragment = '#' . $x[1];
	}
	$path = $path ? $path . '.php' : basename($_SERVER['SCRIPT_NAME']);
	return $path . $query . $fragment;
}

/**
 * @param array<mixed> $data
 */
function do_json( array $data ) : never {
	header('Content-type: application/json; charset=utf-8');
	echo json_encode($data);
	exit;
}

/**
 * @param AssocArray $query
 */
function do_redirect( string $path, array $query = array() ) : never {
	$url = get_url($path, $query);
	header('Location: ' . $url);
	exit;
}

function html_asset( string $src ) : string {
	$buster = '?_' . filemtime($src);
	return $src . $buster;
}

function html( ?string $text ) : string {
	return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8') ?: htmlspecialchars((string)$text, ENT_QUOTES, 'ISO-8859-1');
}

function db() : db_generic {
	return $GLOBALS['db'];
}
