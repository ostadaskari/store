<?php

namespace App\Services;

use SoapClient;

class SoapBehpardashtGateway implements BehpardashtGateway
{
    public function payRequest(array $parameters): string
    {
        $client = new SoapClient(config('services.behpardasht.wsdl'), ['encoding' => 'UTF-8', 'exceptions' => true, 'connection_timeout' => 15]);
        return (string) $client->bpPayRequest($parameters)->return;
    }

    public function verifySettle(array $parameters): string
    {
        $client = new SoapClient(config('services.behpardasht.wsdl'), ['encoding' => 'UTF-8', 'exceptions' => true, 'connection_timeout' => 15]);
        return (string) $client->bpVerifySettleRequest($parameters)->return;
    }
}
