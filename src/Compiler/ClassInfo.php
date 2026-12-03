<?php

declare(strict_types=1);

namespace Phpn\Compiler;

use Phpn\Ast as A;

/** Kompilyatsiya paytidagi klass modeli (meros hisobga olingan) */
final class ClassInfo
{
    public string $cname;          // C'dagi PClass nomi: cls_X
    public ?ClassInfo $parent = null;
    /** @var ClassInfo[] to'g'ridan-to'g'ri interfeyslar */
    public array $directIfaces = [];
    /** @var array<string, ClassInfo> barcha interfeyslar (kichik harfli nom => info) */
    public array $allIfaces = [];

    /**
     * Instance xossalar slot tartibida.
     * @var array<int, array{name: string, vis: int, decl: ClassInfo, default: ?A\Expr, type: ?string, readonly: bool, promoted: bool}>
     */
    public array $props = [];

    /** @var array<string, array{name: string, vis: int, decl: ClassInfo, default: ?A\Expr, cvar: string}> */
    public array $statics = [];

    /**
     * Metodlar (meros bilan), kichik harfli nom => info
     * @var array<string, array{name: string, vis: int, decl: ClassInfo, static: bool, abstract: bool, final: bool, node: A\MethodDecl, cfn: string}>
     */
    public array $methods = [];

    /** @var array<string, array{decl: ClassInfo, node: A\ClassConst, getter: string}> */
    public array $consts = [];

    public bool $built = false;

    public function __construct(public readonly A\ClassDecl $decl)
    {
        $this->cname = 'cls_' . CodeGen::mangle($decl->name);
    }

    public function name(): string
    {
        return $this->decl->name;
    }

    public function lc(): string
    {
        return strtolower($this->decl->name);
    }

    public function isInterface(): bool
    {
        return (bool)($this->decl->flags & A\ClassDecl::INTERFACE);
    }

    public function isAbstract(): bool
    {
        return (bool)($this->decl->flags & (A\ClassDecl::ABSTRACT | A\ClassDecl::TRAIT));
    }

    public function isSubclassOf(ClassInfo $other): bool
    {
        for ($c = $this; $c; $c = $c->parent) {
            if ($c === $other) {
                return true;
            }
        }
        return isset($this->allIfaces[$other->lc()]);
    }

    /**
     * Joriy klass ($scope) dan ko'rinadigan instance xossani topadi.
     * @return array{0: int, 1: array}|null [slot, info]
     */
    public function findProp(string $name, ?ClassInfo $scope): ?array
    {
        if ($scope) {
            foreach ($this->props as $slot => $p) {
                if ($p['name'] === $name && $p['vis'] === A\Vis::PRIVATE && $p['decl'] === $scope) {
                    return [$slot, $p];
                }
            }
        }
        for ($slot = count($this->props) - 1; $slot >= 0; $slot--) {
            $p = $this->props[$slot];
            if ($p['name'] !== $name) {
                continue;
            }
            if ($p['vis'] === A\Vis::PRIVATE && $p['decl'] !== $this && $p['decl'] !== $scope) {
                continue;
            }
            return [$slot, $p];
        }
        return null;
    }

    public static function canAccess(int $vis, ClassInfo $decl, ?ClassInfo $scope): bool
    {
        if ($vis === A\Vis::PUBLIC) {
            return true;
        }
        if ($scope === null) {
            return false;
        }
        if ($vis === A\Vis::PRIVATE) {
            return $scope === $decl;
        }
        return $scope->isSubclassOf($decl) || $decl->isSubclassOf($scope);
    }
}
