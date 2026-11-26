<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/complaints/ComplaintService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $body = apiJsonBody();
    $complaintId = $body['complaintId'] ?? $_GET['id'] ?? null;
    unset($body['complaintId']);
    if ($complaintId === null) {
        throw new InvalidArgumentException('Hiányzó complaintId.');
    }
    $complaint = (new ComplaintService($conn))->update($complaintId, $body, $user->userId ?? null);
    return apiResponse(200, 'Reklamáció frissítve.', $complaint);
});
