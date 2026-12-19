<?php

namespace App\Services;

interface BehpardashtGateway
{
    public function payRequest(array $parameters): string;
    public function verifySettle(array $parameters): string;
}
