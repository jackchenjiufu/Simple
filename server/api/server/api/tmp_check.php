<?php
$action = $_POST["action"] ?? "none";
echo json_encode(["action"=>$action,"post_keys"=>array_keys($_POST)]);

