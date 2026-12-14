<?php
$config = parse_ini_file($_SERVER['DOCUMENT_ROOT'].'/../config.ini');

// include af denne fil medfører automatisk connection. Brug $link

function print_array(&$a) {
  echo "<hr><pre>";
  print_r($a);
  echo "</pre><hr>\n";
}

function sql_connect() {
  global $config;
  $link = new mysqli("localhost", $config["loginuser"], $config["loginpw"], $config["database"]);

  if ($link->connect_errno) {
    printf("Could not connect to database: %s\n", $link->connect_error);
    exit();
  }
  $link->set_charset('utf8');
  return $link;
}

$link=sql_connect();
