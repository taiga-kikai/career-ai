<?php
// ES書類のサンプルを作るテスト補助

namespace Database\Factories;

use App\Models\ApplicationDocument;
use App\Models\CareerApplication;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApplicationDocument>
 */
class ApplicationDocumentFactory extends Factory
{
    /**
     * ES原文と設問・回答を持つ、テスト用書類の初期値を作る。
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'career_application_id' => CareerApplication::factory(),
            'title' => fake()->randomElement(['エントリーシート', '志望動機', '学生時代に力を入れたこと']),
            'raw_text' => fake()->paragraphs(3, true),
            'questions' => [
                ['question' => '学生時代に力を入れたこと', 'answer' => fake()->paragraph()],
            ],
        ];
    }
}
