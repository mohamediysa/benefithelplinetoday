<?php
declare(strict_types=1);

class PlanCounter
{
    private PDO $pdo;
    private int $year;
    /** @var string[] */
    private array $orgs;

    public function __construct(string $dbPath, array $config)
    {
        if (!is_readable($dbPath)) {
            throw new RuntimeException("SQLite DB not found: $dbPath");
        }
        $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->year = (int) ($config['plan_year'] ?? date('Y'));
        $this->orgs = array_map(
            fn($o) => mb_strtolower(trim($o)),
            $config['organizations'] ?? []
        );
    }

    public function count(string $state, string $county): array
    {
        if (!$this->orgs) {
            return ['organizations' => 0, 'products' => 0];
        }
        $state  = strtoupper(trim($state));
        $county = mb_strtolower(trim($county));

        $ph     = implode(',', array_fill(0, count($this->orgs), '?'));
        $base   = "
            FROM plans
            WHERE plan_year = ?
              AND state_abbr = ?
              AND (county_name = ? OR county_name = 'all counties')
              AND plan_type IN ('ma','ma-pd','pdp','pffs','msa','cost','mmp','ma only')
              AND org_key IN ($ph)
        ";
        $params = array_merge([$this->year, $state, $county], $this->orgs);

        $stmt = $this->pdo->prepare("SELECT COUNT(DISTINCT org_key) $base");
        $stmt->execute($params);
        $orgsCount = (int) $stmt->fetchColumn();

        $stmt = $this->pdo->prepare("SELECT COUNT(DISTINCT product_key) $base");
        $stmt->execute($params);
        $prodCount = (int) $stmt->fetchColumn();

        return ['organizations' => $orgsCount, 'products' => $prodCount];
    }
}