<?php

namespace Modules\\Faturacao\\Support;

/**
 * Enumeração oficial do PaymentMechanism no XSD SAF-T AO 1.01_01.
 *
 * A classe centraliza os códigos permitidos para emissão e pré-validação;
 * não atribui automaticamente códigos a meios internos ambíguos.
 */
final class SafTPaymentMechanism
{
    public const CODIGOS_XSD = [
        'CC', 'CD', 'CH', 'CI', 'CO', 'CS', 'DE', 'MB', 'NU', 'OU', 'PR', 'TB',
    ];

    public const CODIGOS_MULTICAIXA = ['MB', 'CD', 'CC'];

    public static function permitido(?string $codigo): bool
    {
        return $codigo !== null && in_array($codigo, self::CODIGOS_XSD, true);
    }

    public static function permitidoParaMulticaixa(?string $codigo): bool
    {
        return $codigo !== null && in_array($codigo, self::CODIGOS_MULTICAIXA, true);
    }
}
