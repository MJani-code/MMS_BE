<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/complaints/ComplaintService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $body = apiJsonBody();
    $complaintId = $body['complaintId'] ?? null;
    $financeId = $body['financeId'] ?? null;
    unset($body['complaintId'], $body['financeId']);
    if ($complaintId === null || $financeId === null) {
        throw new InvalidArgumentException('Hiányzó complaintId vagy financeId.');
    }
    $finance = (new ComplaintService($conn))->updateFinance($complaintId, $financeId, $body, $user->userId ?? null);
    return apiResponse(200, 'Pénzügyi tétel frissítve.', $finance);
});
