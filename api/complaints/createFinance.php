<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/complaints/ComplaintService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $body = apiJsonBody();
    $complaintId = $body['complaintId'] ?? null;
    unset($body['complaintId']);
    if ($complaintId === null) {
        throw new InvalidArgumentException('Hiányzó complaintId.');
    }
    $finance = (new ComplaintService($conn))->createFinance($complaintId, $body, $user->userId ?? null);
    return apiResponse(201, 'Pénzügyi tétel létrehozva.', $finance);
});
