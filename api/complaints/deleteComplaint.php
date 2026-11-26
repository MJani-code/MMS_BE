<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/complaints/ComplaintService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $complaintId = $_GET['id'] ?? null;
    if ($complaintId === null) {
        $body = apiJsonBody();
        $complaintId = $body['complaintId'] ?? null;
    }
    if ($complaintId === null) {
        throw new InvalidArgumentException('Hiányzó complaintId.');
    }
    return apiResponse(200, 'Reklamáció törölve.', (new ComplaintService($conn))->delete($complaintId, $user->userId ?? null));
});
