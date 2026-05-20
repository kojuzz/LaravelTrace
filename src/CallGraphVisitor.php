<?php

namespace GraphTool;

use PhpParser\NodeVisitorAbstract;
use PhpParser\Node;

class CallGraphVisitor extends NodeVisitorAbstract
{
    // Laravel facades to skip when $includeFacades = false
    private const LARAVEL_FACADES = [
        'DB', 'Auth', 'Gate', 'Cache', 'Log', 'Event', 'Queue', 'Storage',
        'Mail', 'Hash', 'Schema', 'Artisan', 'Bus', 'Config', 'Cookie',
        'Crypt', 'File', 'Lang', 'RateLimiter', 'Redis', 'Session',
        'URL', 'Validator', 'Http', 'Str', 'Carbon',
    ];

    private bool $includeFacades;

    // Per-file context (reset in setFilePath)
    private string $currentNamespace = '';
    private string $currentClass     = '';
    private string $currentMethod    = '';
    private string $layer            = '';

    // use ShortName → FQCN map (per file)
    private array $useMap = [];

    // propName → shortClassName (typed properties + constructor injection)
    private array $propertyTypes = [];

    // constructorParamName → shortClassName (used to resolve $this->prop = $param)
    private array $constructorParams = [];

    // localVarName → shortClassName (per-method: new ClassName() and app(ClassName::class))
    private array $localVarTypes = [];

    // Outputs (accumulated across all files)
    public array $classNodes  = [];
    public array $classEdges  = [];
    public array $methodNodes = [];
    public array $methodEdges = [];

    public function __construct(bool $includeFacades = false)
    {
        $this->includeFacades = $includeFacades;
    }

    // Call before traversing each file
    public function setFilePath(string $path): void
    {
        $this->layer            = $this->detectLayer($path);
        $this->currentNamespace = '';
        $this->useMap           = [];
        $this->currentClass     = '';
        $this->currentMethod    = '';
        $this->propertyTypes    = [];
        $this->constructorParams = [];
        $this->localVarTypes    = [];
    }

    private function detectLayer(string $path): string
    {
        $p = str_replace('\\', '/', $path);
        if (str_contains($p, '/Http/Controllers/')) return 'Controller';
        if (str_contains($p, '/Services/'))         return 'Service';
        if (str_contains($p, '/Repositories/'))     return 'Repository';
        if (str_contains($p, '/Models/'))           return 'Model';
        if (str_contains($p, '/Policies/'))         return 'Policy';
        if (str_contains($p, '/Notifications/'))    return 'Notification';
        if (str_contains($p, '/Console/Commands/')) return 'Command';
        if (str_contains($p, '/Http/Middleware/'))  return 'Middleware';
        return 'Other';
    }

    public function enterNode(Node $node): null|int|Node
    {
        // ── Namespace ────────────────────────────────────────────────────────
        if ($node instanceof Node\Stmt\Namespace_) {
            $this->currentNamespace = $node->name ? (string) $node->name : '';
            $this->useMap = [];
            return null;
        }

        // ── Use imports ──────────────────────────────────────────────────────
        if ($node instanceof Node\Stmt\Use_) {
            foreach ($node->uses as $use) {
                $fqcn  = (string) $use->name;
                $alias = $use->alias ? (string) $use->alias : $use->name->getLast();
                $this->useMap[$alias] = $fqcn;
            }
            return null;
        }

        // ── Class definition ─────────────────────────────────────────────────
        if ($node instanceof Node\Stmt\Class_ && $node->name !== null) {
            $this->currentClass      = (string) $node->name;
            $this->propertyTypes     = [];
            $this->constructorParams = [];

            $this->classNodes[$this->currentClass] = [
                'id'        => $this->currentClass,
                'label'     => $this->currentClass,
                'layer'     => $this->layer,
                'namespace' => $this->currentNamespace,
            ];
            return null;
        }

        // ── Typed property declaration ───────────────────────────────────────
        // e.g.  protected ChecklistAssignmentRepository $assignmentRepository;
        if ($node instanceof Node\Stmt\Property) {
            $typeNode = $node->type;
            if ($typeNode instanceof Node\NullableType) {
                $typeNode = $typeNode->type;
            }
            if ($typeNode instanceof Node\Name) {
                $typeName = $typeNode->getLast();
                foreach ($node->props as $prop) {
                    $this->propertyTypes[(string) $prop->name] = $typeName;
                }
            }
            return null;
        }

        // ── Method definition ────────────────────────────────────────────────
        if ($node instanceof Node\Stmt\ClassMethod && $this->currentClass !== '') {
            $methodName          = (string) $node->name;
            $this->currentMethod = $methodName;
            $this->localVarTypes = [];

            $nodeId = "{$this->currentClass}::{$methodName}";
            $this->methodNodes[$nodeId] = [
                'id'    => $nodeId,
                'label' => $methodName,
                'class' => $this->currentClass,
                'layer' => $this->layer,
            ];

            // Map constructor params: name → type (handles both patterns below)
            // Pattern A (Service): protected Repository $repo;   ← already covered by Stmt\Property
            // Pattern B (Controller): protected $service; + __construct(Service $service)
            if ($methodName === '__construct') {
                foreach ($node->params as $param) {
                    if (!($param->var instanceof Node\Expr\Variable)) continue;
                    $paramName = (string) $param->var->name;

                    $typeNode = $param->type;
                    if ($typeNode instanceof Node\NullableType) {
                        $typeNode = $typeNode->type;
                    }
                    if (!($typeNode instanceof Node\Name)) continue;

                    $typeName = $typeNode->getLast();
                    $this->constructorParams[$paramName] = $typeName;

                    // Promoted property  __construct(protected TypeName $prop)
                    if ($param->flags !== 0) {
                        $this->propertyTypes[$paramName] = $typeName;
                    }
                }
            }
            return null;
        }

        // ── Constructor body: $this->prop = $param ───────────────────────────
        // Resolves untyped property pattern used in controllers
        if (
            $node instanceof Node\Expr\Assign
            && $this->currentMethod === '__construct'
            && $node->var instanceof Node\Expr\PropertyFetch
            && $node->var->var instanceof Node\Expr\Variable
            && $node->var->var->name === 'this'
            && $node->expr instanceof Node\Expr\Variable
        ) {
            $propName  = (string) $node->var->name;
            $paramName = (string) $node->expr->name;
            if (isset($this->constructorParams[$paramName])) {
                $this->propertyTypes[$propName] = $this->constructorParams[$paramName];
            }
            return null;
        }

        // ── $var = new ClassName(...) ─────────────────────────────────────────
        if (
            $node instanceof Node\Expr\Assign
            && $node->var instanceof Node\Expr\Variable
            && $node->expr instanceof Node\Expr\New_
            && $node->expr->class instanceof Node\Name
            && $this->currentMethod !== ''
        ) {
            $varName = (string) $node->var->name;
            $this->localVarTypes[$varName] = $node->expr->class->getLast();
            return null;
        }

        // ── $var = app(ClassName::class) ──────────────────────────────────────
        if (
            $node instanceof Node\Expr\Assign
            && $node->var instanceof Node\Expr\Variable
            && $node->expr instanceof Node\Expr\FuncCall
            && $node->expr->name instanceof Node\Name
            && (string) $node->expr->name === 'app'
            && count($node->expr->args) >= 1
            && $node->expr->args[0]->value instanceof Node\Expr\ClassConstFetch
            && $node->expr->args[0]->value->class instanceof Node\Name
            && $node->expr->args[0]->value->name instanceof Node\Identifier
            && (string) $node->expr->args[0]->value->name === 'class'
            && $this->currentMethod !== ''
        ) {
            $varName = (string) $node->var->name;
            $this->localVarTypes[$varName] = $node->expr->args[0]->value->class->getLast();
            return null;
        }

        // ── $this->prop->method() ────────────────────────────────────────────
        if (
            $node instanceof Node\Expr\MethodCall
            && $node->var instanceof Node\Expr\PropertyFetch
            && $node->var->var instanceof Node\Expr\Variable
            && $node->var->var->name === 'this'
            && $node->var->name instanceof Node\Identifier
            && $node->name instanceof Node\Identifier
            && $this->currentClass !== ''
            && $this->currentMethod !== ''
        ) {
            $propName     = (string) $node->var->name;
            $calleeMethod = (string) $node->name;
            $calleeClass  = $this->propertyTypes[$propName] ?? null;

            if ($calleeClass !== null) {
                $this->addEdge($this->currentClass, $this->currentMethod, $calleeClass, $calleeMethod);
            }
            return null;
        }

        // ── $this->method() direct self-call ─────────────────────────────────
        if (
            $node instanceof Node\Expr\MethodCall
            && $node->var instanceof Node\Expr\Variable
            && $node->var->name === 'this'
            && $node->name instanceof Node\Identifier
            && $this->currentClass !== ''
            && $this->currentMethod !== ''
        ) {
            $calleeMethod = (string) $node->name;
            $this->addEdge($this->currentClass, $this->currentMethod, $this->currentClass, $calleeMethod);
            return null;
        }

        // ── app(ClassName::class)->method() ──────────────────────────────────
        if (
            $node instanceof Node\Expr\MethodCall
            && $node->var instanceof Node\Expr\FuncCall
            && $node->var->name instanceof Node\Name
            && (string) $node->var->name === 'app'
            && count($node->var->args) >= 1
            && $node->var->args[0]->value instanceof Node\Expr\ClassConstFetch
            && $node->var->args[0]->value->class instanceof Node\Name
            && $node->var->args[0]->value->name instanceof Node\Identifier
            && (string) $node->var->args[0]->value->name === 'class'
            && $node->name instanceof Node\Identifier
            && $this->currentClass !== ''
            && $this->currentMethod !== ''
        ) {
            $calleeClass  = $node->var->args[0]->value->class->getLast();
            $calleeMethod = (string) $node->name;
            $this->addEdge($this->currentClass, $this->currentMethod, $calleeClass, $calleeMethod);
            return null;
        }

        // ── $localVar->method() ──────────────────────────────────────────────
        if (
            $node instanceof Node\Expr\MethodCall
            && $node->var instanceof Node\Expr\Variable
            && $node->var->name !== 'this'
            && $node->name instanceof Node\Identifier
            && $this->currentClass !== ''
            && $this->currentMethod !== ''
        ) {
            $varName      = (string) $node->var->name;
            $calleeClass  = $this->localVarTypes[$varName] ?? null;
            $calleeMethod = (string) $node->name;
            if ($calleeClass !== null) {
                $this->addEdge($this->currentClass, $this->currentMethod, $calleeClass, $calleeMethod);
            }
            return null;
        }

        // ── ClassName::staticMethod() ────────────────────────────────────────
        if (
            $node instanceof Node\Expr\StaticCall
            && $node->class instanceof Node\Name
            && $node->name instanceof Node\Identifier
            && $this->currentClass !== ''
            && $this->currentMethod !== ''
        ) {
            $calleeClass  = $node->class->getLast();
            $calleeMethod = (string) $node->name;

            if (in_array($calleeClass, ['self', 'static', 'parent'], true)) return null;
            if (!$this->includeFacades && in_array($calleeClass, self::LARAVEL_FACADES, true)) return null;

            $this->addEdge($this->currentClass, $this->currentMethod, $calleeClass, $calleeMethod);
            return null;
        }

        return null;
    }

    public function leaveNode(Node $node): null|int|Node
    {
        if ($node instanceof Node\Stmt\ClassMethod) {
            $this->currentMethod = '';
        }
        if ($node instanceof Node\Stmt\Class_) {
            $this->currentClass = '';
        }
        return null;
    }

    private function addEdge(
        string $callerClass,
        string $callerMethod,
        string $calleeClass,
        string $calleeMethod
    ): void {
        // ── Method-level edge ────────────────────────────────────────────────
        $source  = "{$callerClass}::{$callerMethod}";
        $target  = "{$calleeClass}::{$calleeMethod}";
        $edgeKey = "{$source}→{$target}";

        if (!isset($this->methodEdges[$edgeKey])) {
            $this->methodEdges[$edgeKey] = [
                'source' => $source,
                'target' => $target,
                'label'  => $calleeMethod,
                'type'   => 'Directed',
                'weight' => 1,
            ];
        } else {
            $this->methodEdges[$edgeKey]['weight']++;
        }

        // ── Class-level edge ─────────────────────────────────────────────────
        $classKey = "{$callerClass}→{$calleeClass}";
        if (!isset($this->classEdges[$classKey])) {
            $this->classEdges[$classKey] = [
                'source' => $callerClass,
                'target' => $calleeClass,
                'label'  => $calleeClass,
                'type'   => 'Directed',
                'weight' => 1,
            ];
        } else {
            $this->classEdges[$classKey]['weight']++;
        }

        // Auto-register callee class node if not seen yet (e.g. ResponseService)
        if (!isset($this->classNodes[$calleeClass])) {
            $this->classNodes[$calleeClass] = [
                'id'        => $calleeClass,
                'label'     => $calleeClass,
                'layer'     => 'External',
                'namespace' => '',
            ];
        }

        // Auto-register callee method node
        if (!isset($this->methodNodes[$target])) {
            $this->methodNodes[$target] = [
                'id'    => $target,
                'label' => $calleeMethod,
                'class' => $calleeClass,
                'layer' => $this->classNodes[$calleeClass]['layer'] ?? 'External',
            ];
        }
    }
}
