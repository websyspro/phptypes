<?php

declare(strict_types=1);

/** Classes que vêm com o PHP instalado, no mesmo formato das lidas por Declaracoes. */
final class Nativas
{
    /** Extensões cujas propriedades aparecem todas na reflexão; nas outras, algumas só existem em execução. */
    private const PROPRIEDADES_CONFIAVEIS = ['Core', 'standard', 'SPL'];

    /** @var array<string, ?array> */
    private static array $lidas = [];

    /** @param string $nome completo, como "\DateTime" */
    public static function classe(string $nome): ?array
    {
        return self::$lidas[strtolower($nome)] ??= self::ler(substr($nome, 1));
    }

    private static function ler(string $nome): ?array
    {
        if (!class_exists($nome, false) && !interface_exists($nome, false)) {
            return null;
        }
        $r = new ReflectionClass($nome);
        if (!$r->isInternal()) {
            return null; // uma classe deste servidor, não do PHP
        }

        $membros = [];
        foreach ($r->getMethods() as $m) {
            if ($m->getDeclaringClass()->getName() === $r->getName()) {
                $membros[] = [
                    'nome' => $m->getName(),
                    'especie' => 'metodo',
                    'tipo' => self::tipo($m->getReturnType() ?? $m->getTentativeReturnType(), $r),
                    'parametros' => array_map(fn (ReflectionParameter $p) => self::parametro($p, $r), $m->getParameters()),
                ] + self::acesso($m);
            }
        }
        foreach ($r->getProperties() as $p) {
            if ($p->getDeclaringClass()->getName() === $r->getName()) {
                $membros[] = [
                    'nome' => $p->getName(), 'especie' => 'propriedade', 'tipo' => self::tipo($p->getType(), $r),
                    'parametros' => [],
                ] + self::acesso($p);
            }
        }
        foreach ($r->getReflectionConstants() as $c) {
            if ($c->getDeclaringClass()->getName() === $r->getName()) {
                $caso = $c->isEnumCase();
                $membros[] = [
                    'nome' => $c->getName(), 'especie' => $caso ? 'caso' : 'constante',
                    'tipo' => $caso ? '\\' . $r->getName() : '', 'estatico' => false, 'parametros' => [],
                    'visibilidade' => $c->isPublic() ? 'public' : 'protected',
                ];
            }
        }

        $pai = $r->getParentClass();

        return [
            'nome' => '\\' . $r->getName(),
            'de' => 0,
            'ate' => 0,
            'enum' => false, // name, value e cases() já vêm da reflexão
            'trait' => false,
            'interface' => $r->isInterface(),
            'modificadores' => $r->isInterface() ? '' : implode(' ', Reflection::getModifierNames($r->getModifiers())),
            'dinamica' => $r->getName() === 'stdClass'
                || !in_array($r->getExtensionName(), self::PROPRIEDADES_CONFIAVEIS, true),
            'externa' => true,
            'nativa' => true,
            'pais' => $pai === false ? [] : ['\\' . $pai->getName()],
            'interfaces' => array_map(fn (string $i) => "\\$i", $r->getInterfaceNames()),
            'traits' => [],
            'mixins' => [],
            'membros' => $membros,
        ];
    }

    private static function parametro(ReflectionParameter $p, ReflectionClass $r): array
    {
        $tipo = self::tipo($p->getType(), $r);

        return [
            'nome' => '$' . $p->getName(), 'tipo' => $tipo, 'nativo' => $tipo,
            'ref' => $p->isPassedByReference(), 'variadico' => $p->isVariadic(),
        ] + self::padrao($p);
    }

    /** @return array{padrao?: string} */
    public static function padrao(ReflectionParameter $p): array
    {
        if (!$p->isDefaultValueAvailable()) {
            return $p->isOptional() && !$p->isVariadic() ? ['padrao' => '…'] : [];
        }
        $valor = $p->getDefaultValue();

        return ['padrao' => $p->isDefaultValueConstant() ? $p->getDefaultValueConstantName() : match (true) {
            is_array($valor) => $valor === [] ? '[]' : '[…]',
            $valor === null, is_bool($valor), is_float($valor) => json_encode($valor),
            is_scalar($valor) => var_export($valor, true),
            default => '…',
        }];
    }

    private static function acesso(ReflectionMethod|ReflectionProperty $m): array
    {
        return [
            'estatico' => $m->isStatic(),
            'visibilidade' => $m->isPublic() ? 'public' : ($m->isProtected() ? 'protected' : 'private'),
        ];
    }

    private static function tipo(?ReflectionType $tipo, ReflectionClass $r): string
    {
        return Tipos::resolver((string) $tipo, fn (string $nome) => match (strtolower($nome)) {
            'self' => '\\' . $r->getName(),
            default => '\\' . ltrim($nome, '\\'),
        });
    }
}
