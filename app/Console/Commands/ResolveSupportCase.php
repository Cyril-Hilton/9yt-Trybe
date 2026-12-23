<?php

namespace App\Console\Commands;

use App\Services\Operations\VerifiedSupportResolution;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class ResolveSupportCase extends Command
{
    protected $signature = 'support:resolve-case {id : Technical support case ID} {--release= : Exact deployed 40-character commit SHA} {--verification= : regression-tested-on-live-release, attesting the case-specific regression passed on that release}';

    protected $description = 'Notify one technical support case after a verified deployed update; keep it open for customer confirmation.';

    public function handle(VerifiedSupportResolution $resolution): int
    {
        $id = filter_var($this->argument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->error('Choose a valid support case ID.');

            return self::FAILURE;
        }
        try {
            $result = $resolution->notify($id, (string) $this->option('release'), (string) $this->option('verification'));
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (ModelNotFoundException) {
            $this->error('Support case not found.');

            return self::FAILURE;
        }
        $this->info('Support case update: '.$result['status'].'.');

        return $result['status'] === 'delivery-review-required' ? self::FAILURE : self::SUCCESS;
    }
}
