<?php

namespace App\Console\Commands;

use App\Domain\PublicLab\Models\RulePieceRequest;
use App\Domain\StrategyCompiler\Blocks\Vocabulary;
use Illuminate\Console\Command;

/** The pieces the owner asked for in the strategy builder: list them, or mark one added once its block exists. */
class LabPiecesCommand extends Command
{
    protected $signature = 'lab:pieces {action=list : list|added} {id? : request id} {block? : the vocabulary block that answers it}';

    protected $description = 'List the builder pieces asked for, or mark one added (SB-3 §4e)';

    public function handle(Vocabulary $vocabulary): int
    {
        if ($this->argument('action') === 'added') {
            $req = RulePieceRequest::find((int) $this->argument('id'));
            $block = (string) $this->argument('block');
            if (! $req || $vocabulary->block($block) === null) {
                $this->error('Give a request id and a block that exists in contracts/strategy_vocabulary.json.');

                return self::FAILURE;
            }
            $req->update(['status' => 'added', 'block' => $block]);
            $this->info("#{$req->id} added as {$block}");

            return self::SUCCESS;
        }
        $this->line(json_encode(RulePieceRequest::query()->latest('id')->get(['id', 'lab_rule_draft_id', 'video_at', 'status', 'block', 'text'])->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
