<?php

namespace App\Models;

use App\Support\TradeInForm;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Réponse à un point du formulaire d'état, avec la déduction de ce jour-là. Ne change jamais. */
class TradeInCheck extends Model
{
    public $timestamps = false;

    protected $fillable = ['trade_in_id', 'point', 'answer', 'deduction'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Une réponse de troc ne se modifie pas.'));
        static::deleting(fn () => throw new LogicException('Une réponse de troc ne se supprime pas.'));
    }

    protected function casts(): array
    {
        return ['deduction' => 'integer'];
    }

    public function isBlocking(): bool
    {
        return isset(TradeInForm::BLOCKING[$this->point]);
    }

    public function pointLabel(): string
    {
        return TradeInForm::pointLabel($this->point);
    }

    public function answerLabel(): string
    {
        return $this->isBlocking() ? ucfirst($this->answer) : TradeInForm::answers($this->point)[$this->answer] ?? $this->answer;
    }
}
