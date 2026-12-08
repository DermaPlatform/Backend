<?php

namespace Database\Seeders;

use App\Enums\SubscriptionStatus;
use App\Models\DoctorSchedule;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * An Arabic cosmetic clinic catalog so the platform can be demoed without
 * hand entry. Prices here are the catalog's reference price; each doctor sets
 * their own on the services they offer.
 */
class CatalogSeeder extends Seeder
{
    public const CONSULTATIONS = 'الاستشارات والفحص';

    public const INJECTABLES = 'الحقن التجميلية';

    public const LASER = 'الليزر';

    public const SKINCARE = 'العناية بالبشرة';

    /**
     * @var array<string, array<int, array{name: string, price: float, description: string}>>
     */
    private array $catalog = [
        self::CONSULTATIONS => [
            ['name' => 'استشارة تجميلية', 'price' => 50.00, 'description' => 'جلسة تقييم مع الطبيبة لتحديد احتياجات بشرتك ووضع خطة علاج تجميلية مناسبة.'],
            ['name' => 'فحص جلدي شامل', 'price' => 60.00, 'description' => 'تقييم كامل لحالة الجلد والشعر والأظافر مع خطة عناية.'],
            ['name' => 'علاج حب الشباب وآثاره', 'price' => 75.00, 'description' => 'بروتوكول متدرّج لحب الشباب وآثاره مع متابعة دورية.'],
            ['name' => 'استشارة تجميلية عن بُعد', 'price' => 50.00, 'description' => 'صف حالتك مع صور، وتصلك إجابة مكتوبة من الطبيبة خلال 24 ساعة.'],
        ],
        self::INJECTABLES => [
            ['name' => 'بوتوكس لخطوط التعبير', 'price' => 320.00, 'description' => 'حقن دقيقة لتنعيم خطوط الجبهة وحول العينين بمظهر طبيعي.'],
            ['name' => 'فيلر الشفاه', 'price' => 400.00, 'description' => 'تحديد وترطيب الشفاه وإبراز حجمها بتدرّج يناسب ملامح الوجه.'],
            ['name' => 'فيلر الخدود ونحت الوجه', 'price' => 450.00, 'description' => 'استعادة امتلاء الخدود وتحديد خط الفك لملامح أكثر تناسقاً.'],
            ['name' => 'إبر النضارة (ميزوثيرابي)', 'price' => 200.00, 'description' => 'فيتامينات وأحماض هيالورونيك تحقن سطحياً لإشراقة وترطيب البشرة.'],
        ],
        self::LASER => [
            ['name' => 'إزالة الشعر بالليزر - منطقة صغيرة', 'price' => 120.00, 'description' => 'جلسة ليزر لمنطقة صغيرة مثل الوجه أو الإبطين.'],
            ['name' => 'إزالة الشعر بالليزر - منطقة كبيرة', 'price' => 250.00, 'description' => 'جلسة ليزر لمنطقة كبيرة مثل الساقين أو الظهر.'],
            ['name' => 'علاج التصبغات بالليزر', 'price' => 280.00, 'description' => 'يستهدف الكلف والنمش وبقع الشمس لتوحيد لون البشرة.'],
            ['name' => 'تقشير بالليزر الكربوني', 'price' => 220.00, 'description' => 'تنظيف عميق للمسام وتقليل الدهون مع إشراقة فورية.'],
        ],
        self::SKINCARE => [
            ['name' => 'هيدرافيشل', 'price' => 180.00, 'description' => 'تنظيف وتقشير وترطيب عميق بخطوات متعددة في جلسة واحدة.'],
            ['name' => 'تنظيف بشرة عميق', 'price' => 85.00, 'description' => 'تنظيف احترافي واستخراج الرؤوس السوداء وترطيب.'],
            ['name' => 'تقشير كيميائي', 'price' => 150.00, 'description' => 'علاج التصبغات وآثار الحبوب بأحماض طبية آمنة.'],
            ['name' => 'ديرمابن (الإبر الدقيقة)', 'price' => 230.00, 'description' => 'تحفيز الكولاجين لعلاج الندبات والمسام الواسعة وتجديد البشرة.'],
        ],
    ];

    public function run(): void
    {
        foreach ($this->catalog as $categoryName => $services) {
            $category = ServiceCategory::firstOrCreate(['name' => $categoryName]);

            foreach ($services as $service) {
                Service::firstOrCreate(
                    ['name' => $service['name']],
                    [
                        'category_id' => $category->id,
                        'description' => $service['description'],
                        'price' => $service['price'],
                        'is_active' => true,
                    ]
                );
            }
        }

        $this->seedDoctors();
    }

    private function seedDoctors(): void
    {
        $service = fn (string $name): int => Service::query()->where('name', $name)->firstOrFail()->id;

        $rana = User::query()
            ->where('email', 'doctor@beauty.test')
            ->firstOrFail();

        $omar = User::factory()->doctor()->create([
            'name' => 'د. عمر الخطيب',
            'email' => 'omar@beauty.test',
            'phone' => '0590000004',
        ]);

        $samer = User::factory()->doctor()->create([
            'name' => 'د. سامر ناصر',
            'email' => 'samir@beauty.test',
            'phone' => '0590000005',
            'is_active' => false,
        ]);

        $noor = User::factory()->doctor()->create([
            'name' => 'د. نور صالح',
            'email' => 'noor@beauty.test',
            'phone' => '0590000006',
        ]);

        $this->configureDoctor(
            $rana,
            specialty: 'طب التجميل',
            acceptsOnlineConsultations: true,
            subscriptionStatus: SubscriptionStatus::Active,
            subscriptionEndsAt: now()->addYear(),
            services: [
                $service('استشارة تجميلية') => ['price' => 50.00, 'duration_minutes' => 30, 'is_active' => true],
                $service('بوتوكس لخطوط التعبير') => ['price' => 320.00, 'duration_minutes' => 30, 'is_active' => true],
                $service('فيلر الشفاه') => ['price' => 400.00, 'duration_minutes' => 45, 'is_active' => true],
                $service('هيدرافيشل') => ['price' => 180.00, 'duration_minutes' => 60, 'is_active' => true],
            ],
        );

        $this->configureDoctor(
            $omar,
            specialty: 'الليزر والعناية بالبشرة',
            acceptsOnlineConsultations: true,
            subscriptionStatus: SubscriptionStatus::Active,
            subscriptionEndsAt: now()->addYear(),
            services: [
                $service('إزالة الشعر بالليزر - منطقة صغيرة') => ['price' => 110.00, 'duration_minutes' => 30, 'is_active' => true],
                $service('إزالة الشعر بالليزر - منطقة كبيرة') => ['price' => 240.00, 'duration_minutes' => 60, 'is_active' => true],
                $service('علاج التصبغات بالليزر') => ['price' => 280.00, 'duration_minutes' => 45, 'is_active' => true],
                $service('تقشير بالليزر الكربوني') => ['price' => 220.00, 'duration_minutes' => 45, 'is_active' => true],
            ],
        );

        $this->configureDoctor(
            $samer,
            specialty: 'الحقن التجميلية',
            acceptsOnlineConsultations: false,
            subscriptionStatus: SubscriptionStatus::Active,
            subscriptionEndsAt: now()->addYear(),
            services: [
                $service('فيلر الخدود ونحت الوجه') => ['price' => 450.00, 'duration_minutes' => 45, 'is_active' => true],
            ],
        );

        $this->configureDoctor(
            $noor,
            specialty: 'طب التجميل',
            acceptsOnlineConsultations: true,
            subscriptionStatus: SubscriptionStatus::Expired,
            subscriptionEndsAt: now()->subDay(),
            services: [
                $service('إبر النضارة (ميزوثيرابي)') => ['price' => 200.00, 'duration_minutes' => 30, 'is_active' => true],
            ],
        );
    }

    /**
     * @param  array<int, array{price: float, duration_minutes: int, is_active: bool}>  $services
     */
    private function configureDoctor(
        User $doctor,
        string $specialty,
        bool $acceptsOnlineConsultations,
        SubscriptionStatus $subscriptionStatus,
        \DateTimeInterface $subscriptionEndsAt,
        array $services,
    ): void {
        $doctor->doctorProfile()->update([
            'specialty' => $specialty,
            'accepts_appointments' => true,
            'accepts_online_consultations' => $acceptsOnlineConsultations,
            'subscription_status' => $subscriptionStatus,
            'subscription_ends_at' => $subscriptionEndsAt,
        ]);

        $doctor->offeredServices()->sync($services);

        foreach (range(0, 4) as $weekday) {
            DoctorSchedule::query()->updateOrCreate(
                [
                    'doctor_id' => $doctor->id,
                    'weekday' => $weekday,
                ],
                [
                    'starts_at' => '09:00:00',
                    'ends_at' => '17:00:00',
                    'slot_minutes' => 30,
                    'is_active' => true,
                ],
            );
        }
    }
}
