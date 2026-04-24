<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

/**
 * Custom Security Analysis Command for Laravel 12
 *
 * Menggantikan Enlightn yang belum kompatibel dengan Laravel 12
 * Melakukan analisis keamanan dasar aplikasi Laravel
 */
class SecurityCheck extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'security:check
                            {--detailed : Show detailed output}
                            {--fix : Auto-fix issues where possible}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Run security analysis on Laravel application';

    /**
     * Security issues found
     */
    private array $issues = [];

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('🔒 Laravel Security Analysis');
        $this->info('================================');

        $this->checkEnvironment();
        $this->checkDatabase();
        $this->checkRoutes();
        $this->checkFiles();
        $this->checkConfiguration();

        $this->displayResults();

        return count($this->issues) > 0 ? 1 : 0;
    }

    /**
     * Check environment security
     */
    private function checkEnvironment(): void
    {
        $this->info('📋 Checking Environment...');

        // Check APP_DEBUG
        if (config('app.debug') && app()->environment('production')) {
            $this->addIssue('HIGH', 'APP_DEBUG is enabled in production', 'config/app.php');
        }

        // Check APP_KEY
        if (config('app.key') === null || config('app.key') === '') {
            $this->addIssue('CRITICAL', 'APP_KEY is not set', '.env');
        }

        // Check session security
        if (config('session.secure') === false && app()->environment('production')) {
            $this->addIssue('MEDIUM', 'Session cookies are not secure (HTTPS only)', 'config/session.php');
        }

        $this->info('   ✓ Environment checks completed');
    }

    /**
     * Check database security
     */
    private function checkDatabase(): void
    {
        $this->info('🗄️  Checking Database...');

        try {
            // Check if we can connect
            DB::connection()->getPdo();

            // Check for vulnerable queries (basic)
            $this->checkForUnsafeQueries();

        } catch (\Exception $e) {
            $this->addIssue('CRITICAL', 'Database connection failed: ' . $e->getMessage(), 'config/database.php');
        }

        $this->info('   ✓ Database checks completed');
    }

    /**
     * Check routes security
     */
    private function checkRoutes(): void
    {
        $this->info('🛣️  Checking Routes...');

        $routes = Route::getRoutes();
        $insecureRoutes = 0;

        foreach ($routes as $route) {
            // Check for routes without auth middleware
            $middlewares = $route->middleware();
            $hasAuth = in_array('auth', $middlewares);

            // Flag potentially sensitive routes without auth
            $uri = $route->uri();
            if (!$hasAuth && (
                str_contains($uri, 'admin') ||
                str_contains($uri, 'user') ||
                str_contains($uri, 'profile') ||
                str_contains($uri, 'settings')
            )) {
                $insecureRoutes++;
            }
        }

        if ($insecureRoutes > 0) {
            $this->addIssue('MEDIUM', "{$insecureRoutes} potentially sensitive routes without authentication", 'routes/');
        }

        $this->info('   ✓ Route checks completed');
    }

    /**
     * Check file permissions and sensitive files
     */
    private function checkFiles(): void
    {
        $this->info('📁 Checking Files...');

        $sensitiveFiles = [
            '.env',
            '.env.example',
            'storage/logs/laravel.log',
            'storage/app/',
            'bootstrap/cache/',
        ];

        foreach ($sensitiveFiles as $file) {
            $path = base_path($file);
            if (File::exists($path)) {
                // Check if .env files are readable
                if (str_contains($file, '.env') && is_readable($path)) {
                    $this->addIssue('HIGH', "Environment file {$file} is readable", $file);
                }
            }
        }

        $this->info('   ✓ File checks completed');
    }

    /**
     * Check configuration security
     */
    private function checkConfiguration(): void
    {
        $this->info('⚙️  Checking Configuration...');

        // Check CORS settings
        if (config('cors.allowed_origins') === ['*']) {
            $this->addIssue('MEDIUM', 'CORS allows all origins (*)', 'config/cors.php');
        }

        // Check rate limiting
        $throttle = config('cache.default');
        if ($throttle === 'file') {
            $this->addIssue('LOW', 'Using file cache for rate limiting (consider Redis)', 'config/cache.php');
        }

        $this->info('   ✓ Configuration checks completed');
    }

    /**
     * Check for potentially unsafe database queries
     */
    private function checkForUnsafeQueries(): void
    {
        // This is a basic check - in real implementation you'd analyze actual queries
        // For now, just check if raw queries exist in codebase
        $files = File::allFiles(app_path());
        $rawQueryCount = 0;

        foreach ($files as $file) {
            $content = File::get($file->getPathname());
            if (preg_match('/DB::select\(|DB::raw\(|Query::raw\(/', $content)) {
                $rawQueryCount++;
            }
        }

        if ($rawQueryCount > 0) {
            $this->addIssue('LOW', "{$rawQueryCount} raw database queries found (review for SQL injection)", 'app/');
        }
    }

    /**
     * Add security issue to the list
     */
    private function addIssue(string $severity, string $message, string $location): void
    {
        $this->issues[] = [
            'severity' => $severity,
            'message' => $message,
            'location' => $location,
        ];
    }

    /**
     * Display analysis results
     */
    private function displayResults(): void
    {
        $this->info('');
        $this->info('📊 Security Analysis Results');
        $this->info('===========================');

        if (empty($this->issues)) {
            $this->info('✅ No security issues found!');
            return;
        }

        $severityColors = [
            'CRITICAL' => 'red',
            'HIGH' => 'yellow',
            'MEDIUM' => 'cyan',
            'LOW' => 'gray',
        ];

        $severityCounts = array_count_values(array_column($this->issues, 'severity'));

        foreach (['CRITICAL', 'HIGH', 'MEDIUM', 'LOW'] as $severity) {
            if (isset($severityCounts[$severity])) {
                $this->line("  <fg={$severityColors[$severity]}>{$severity}: {$severityCounts[$severity]} issues</>");
            }
        }

        $this->info('');
        $this->info('📋 Detailed Issues:');

        foreach ($this->issues as $issue) {
            $color = $severityColors[$issue['severity']] ?? 'white';
            $this->line("  <fg={$color}>{$issue['severity']}</> - {$issue['message']}");
            $this->line("    📍 Location: {$issue['location']}");
            $this->line('');
        }

        $this->warn("⚠️  Found " . count($this->issues) . " security issues that need attention.");
    }
}
