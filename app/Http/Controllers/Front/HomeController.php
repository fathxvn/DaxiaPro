<?php

namespace App\Http\Controllers\Front;

use App\Http\Controllers\Controller;
use App\Models\InvestmentPlan;
use App\Models\ManagementTeam;
use App\Models\ClientReview;
use App\Services\LozandServices;
use App\Support\OfflineDevelopment;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    public function index()
    {
        $page_title = __("Home");
        $template = config('site.template');
        $unavailableView = "templates.$template.blades.pages.home-unavailable";

        if (OfflineDevelopment::active()) {
            return view($unavailableView, compact('page_title'));
        }

        $lozand = new LozandServices();
        $marketStats = $lozand->marketStocks()['data'] ?? [];
        if (!is_array($marketStats)) {
            return view($unavailableView, compact('page_title'));
        }
        $marketStats = array_filter($marketStats, fn ($ticker) => is_array($ticker)
            && !empty($ticker['ticker'])
            && is_numeric($ticker['current_price'] ?? null)
            && is_numeric($ticker['change_1d_percentage'] ?? null));
        if ($marketStats === []) {
            return view($unavailableView, compact('page_title'));
        }

        $aapl = $lozand->ticker('AAPL')['data'] ?? [];
        if (!is_numeric($aapl['change_1d_percentage'] ?? null)) {
            return view($unavailableView, compact('page_title'));
        }

        $btc = $lozand->futureTicker('BTCUSDT')['data'] ?? [];
        if (!is_numeric($btc['change_1d_percentage'] ?? null) || !is_numeric($btc['current_price'] ?? null)) {
            return view($unavailableView, compact('page_title'));
        }

        $investmentPlans = InvestmentPlan::active()
            ->orderBy('min_investment')
            // ->limit(3)
            ->get();

        $path = public_path('assets/templates/' . $template . '/images/mockups/');
        $images = glob($path . '*.{png,jpg,jpeg}', GLOB_BRACE);
        $mockups = array_map(function ($image) use ($template) {
            return asset('assets/templates/' . $template . '/images/mockups/' . basename($image));
        }, $images);

        $regulatoryCompliance = json_decode(getSetting('regulatory_compliance'), true);

        $sectors = config('sectors');

        $management_team = ManagementTeam::get();
        $reviews = ClientReview::all();

        return view('templates.' . $template . '.blades.pages.index', compact(
            'investmentPlans',
            'mockups',
            'marketStats',
            'regulatoryCompliance',
            'sectors',
            'page_title',
            'aapl',
            'btc',
            'management_team',
            'reviews'
        ));
    }


    // Investment Plans Page
    public function investmentPlans()
    {
        // check if stocks module is enabled
        if (!moduleEnabled('investment_module')) {
            abort(403, __("Investment Plans are currently disabled check back later"));
        }

        $template = config('site.template');
        $investment_plans = InvestmentPlan::active()
            ->orderBy('min_investment')
            ->get();

        $page_title = __("Investment Plans");
        $page_description = __("Choose the best investment plan for you. We offer investments plans across stocks, crypto, forex, real estate and more.");

        $recommended_plans = $investment_plans->where('is_featured', 1);

        return view('templates.' . $template . '.blades.pages.investments-plans', compact(
            'investment_plans',
            'recommended_plans',
            'page_title',
            'page_description'
        ));
    }


    // About us
    public function aboutUs()
    {
        $template = config('site.template');
        $page_title = __("About Us");
        $page_description = __(":name is a leading financial services company that provides investment opportunities across stocks, crypto, forex, real estate and more.", ['name' => getSetting('name')]);
        return view('templates.' . $template . '.blades.pages.about', compact(
            'page_title',
            'page_description'
        ));
    }

    // License
    public function license()
    {
        $template = config('site.template');
        $page_title = __("Regulatory Compliance");
        $regulatoryCompliance = json_decode(getSetting('regulatory_compliance'), true);
        return view('templates.' . $template . '.blades.pages.license', compact(
            'page_title',
            'regulatoryCompliance'
        ));
    }

    // Contact
    public function contact()
    {
        $template = config('site.template');
        $page_title = __("Contact Us");
        $page_description = __(":name Support is available 24/7 to assist you with any questions or concerns.", ['name' => getSetting('name')]);
        return view('templates.' . $template . '.blades.pages.contact', compact(
            'page_title',
            'page_description'
        ));
    }

    public function contactSend(Request $request)
    {
        $rules = [
            'name' => 'required|string|max:100|regex:/^[a-zA-Z\s\.]+$/',
            'email' => 'required|email:rfc,dns|max:255',
            'subject' => 'required|string|max:200',
            'message' => 'required|string|max:3000',
        ];

        if (getSetting('google_recaptcha') == 'enabled') {
            $rules['g-recaptcha-response'] = 'required|captcha';
        }

        $request->validate($rules, [
            'name.regex' => __('Name contains invalid characters.'),
            'g-recaptcha-response.required' => __('Please verify that you are not a robot.'),
            'g-recaptcha-response.captcha' => __('Captcha error! try again later or contact site admin.'),
        ]);

        // Sanitization to prevent XSS and injection when rendered in blade/emails
        $name = strip_tags($request->name);
        $subject = strip_tags($request->subject);
        $message = strip_tags($request->message);

        //send email
        try {
            $adminEmail = getSetting('email');
            if ($adminEmail) {
                \Illuminate\Support\Facades\Mail::to($adminEmail)->send(new \App\Mail\ContactEmail(
                    $name,
                    $request->email,
                    $message,
                    $subject
                ));
            }

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'action' => 'reset'
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => __('Your message has been dispatched to our support team. We will contact you shortly.'),
            'action' => 'reset'
        ]);
    }


    // privacy policy
    public function privacyPolicy()
    {
        $template = config('site.template');
        $page_title = __("Privacy Policy");
        $page_description = __(":name is committed to protecting your privacy. This Privacy Policy explains how we collect, use, disclose, and safeguard your information when you visit our website.", ['name' => getSetting('name')]);
        return view('templates.' . $template . '.blades.pages.privacy-policy', compact(
            'page_title',
            'page_description'
        ));
    }

    // terms and conditions
    public function termsAndConditions()
    {
        $template = config('site.template');
        $page_title = __("Terms and Conditions");
        $page_description = __("Our Terms and Conditions outline the rules and guidelines for using our website and services. By accessing or using our website, you agree to be bound by these terms.", ['name' => getSetting('name')]);
        return view('templates.' . $template . '.blades.pages.terms-and-conditions', compact(
            'page_title',
            'page_description'
        ));
    }

    // risk disclosure
    public function riskDisclosure()
    {
        $template = config('site.template');
        $page_title = __("Risk Disclosure");
        $page_description = __("Our Risk Disclosure outlines the risks associated with investing in our platform. By investing, you acknowledge and accept these risks.", ['name' => getSetting('name')]);
        return view('templates.' . $template . '.blades.pages.risk-disclosure', compact(
            'page_title',
            'page_description'
        ));
    }

}
