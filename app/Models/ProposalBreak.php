<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProposalBreak extends Model
{
    use HasFactory;

    /**
     * まとめて代入できる項目。
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'application_id',
        'break_in',
        'break_out',
    ];

    /**
     * この休憩が属する修正申請とのリレーション。
     *
     * @return BelongsTo
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }
}
