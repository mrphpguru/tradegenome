<?php

namespace App\Domain\BrokerImport\Enums;

enum BrokerSource: string
{
    case KotakNeoPositions = 'kotak_neo_positions';
    case KotakNeoContractNote = 'kotak_neo_contract_note';
    case SmartApiPositions = 'smartapi_positions';
}
