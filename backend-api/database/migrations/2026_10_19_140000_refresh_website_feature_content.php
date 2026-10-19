<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Website content refresh (2026-10-19): the Features, Home and FAQ defaults now list WhatsApp
 * Flows, Channels, Meta templates + Broadcast, every journey node, the new Ads options and the
 * Inbox handover. A section saved in Website Content replaces its default as a whole, so a saved
 * copy that is EXACTLY the old default is removed here and the new default shows. A section the
 * Super Admin changed by hand is left alone.
 */
return new class extends Migration
{
    private const OLD_DEFAULTS = array (
  'home' => 
  array (
    'hero' => 
    array (
      'eyebrow' => 'WhatsApp marketing + CRM + Social, all in one',
      'title' => 'Grow your business on WhatsApp — and everywhere your customers are',
      'subtitle' => 'Send notifications and campaigns, build no-code chatbot journeys, capture and close leads in a built-in CRM, and run Facebook & Instagram posts and ads — from one dashboard.',
      'primary_cta' => 'Get started',
      'secondary_cta' => 'See features',
    ),
    'highlights' => 
    array (
      0 => 
      array (
        'value' => 'QR + Cloud API',
        'label' => 'Connect with a QR scan or the official Meta Cloud API',
      ),
      1 => 
      array (
        'value' => '29 node types',
        'label' => 'in the drag-and-drop Journey Builder',
      ),
      2 => 
      array (
        'value' => '1 dashboard',
        'label' => 'for WhatsApp, CRM, social media and ads',
      ),
      3 => 
      array (
        'value' => 'REST API',
        'label' => 'with API keys and webhooks for developers',
      ),
    ),
    'features_title' => 'Everything you need to talk to customers and sell more',
    'features_subtitle' => 'Each module works on its own, and together they share one contact list, one team and one bill.',
    'steps_title' => 'Live in minutes',
    'steps' => 
    array (
      0 => 
      array (
        'title' => 'Create your account',
        'description' => 'Sign up, pick a plan and invite your team.',
      ),
      1 => 
      array (
        'title' => 'Connect WhatsApp',
        'description' => 'Scan a QR code or link the official Meta Cloud API — your first number is included in your plan.',
      ),
      2 => 
      array (
        'title' => 'Import contacts & build journeys',
        'description' => 'Upload contacts, set up templates and drag together a chatbot journey.',
      ),
      3 => 
      array (
        'title' => 'Engage, convert, measure',
        'description' => 'Send campaigns, capture leads into the CRM and track everything in analytics.',
      ),
    ),
    'industries_title' => 'Built for every business that sells on WhatsApp',
    'industries' => 
    array (
      0 => 
      array (
        'title' => 'Retail & e-commerce',
        'description' => 'Order updates, catalogues, offers and abandoned-cart follow-ups.',
      ),
      1 => 
      array (
        'title' => 'Education & coaching',
        'description' => 'Student records, fee reminders and attendance alerts to parents.',
      ),
      2 => 
      array (
        'title' => 'Real estate',
        'description' => 'Capture Facebook lead-ad enquiries and follow up instantly on WhatsApp.',
      ),
      3 => 
      array (
        'title' => 'Services & agencies',
        'description' => 'Manage many client accounts as a reseller agent from one login.',
      ),
    ),
    'cta' => 
    array (
      'title' => 'Ready to grow on WhatsApp?',
      'subtitle' => 'Create your account in a minute. Pick a plan when you are ready.',
      'button' => 'Create free account',
    ),
  ),
  'features' => 
  array (
    'title' => 'Features',
    'subtitle' => 'One platform, every channel your customers use.',
    'modules' => 
    array (
      0 => 
      array (
        'icon' => 'message',
        'title' => 'WhatsApp messaging',
        'description' => 'Reach customers where they read messages.',
        'bullets' => 
        array (
          0 => 'Connect by QR scan or the official Meta Cloud API',
          1 => 'Several WhatsApp numbers per account',
          2 => 'Templates with variables and media',
          3 => 'Send to one contact, a group, a bulk list or a CSV batch',
          4 => 'Schedule messages ahead of time',
          5 => 'Complete message logs and delivery status',
        ),
      ),
      1 => 
      array (
        'icon' => 'workflow',
        'title' => 'Journey Builder & chatbots',
        'description' => 'Automate conversations without writing code.',
        'bullets' => 
        array (
          0 => 'Drag-and-drop canvas with 29 node types',
          1 => 'Questions, buttons, lists, conditions and delays',
          2 => 'Keyword and click-to-WhatsApp ad triggers',
          3 => 'AI reply, agent and knowledge-base nodes',
          4 => 'Versioning, draft and publish',
        ),
      ),
      2 => 
      array (
        'icon' => 'users',
        'title' => 'Built-in CRM',
        'description' => 'Every conversation becomes a lead you can track.',
        'bullets' => 
        array (
          0 => 'Contacts and leads linked together',
          1 => 'Kanban pipeline, tags and lead status',
          2 => 'Assign leads to team members',
          3 => 'Bulk actions and CRM analytics',
        ),
      ),
      3 => 
      array (
        'icon' => 'share',
        'title' => 'Social media',
        'description' => 'Manage Facebook and Instagram from the same place.',
        'bullets' => 
        array (
          0 => 'Connect Facebook Pages and Instagram accounts',
          1 => 'Publish posts and track insights',
          2 => 'Social inbox for Messenger and Instagram messages',
          3 => 'Automatic replies to comments',
          4 => 'Social analytics and reports',
        ),
      ),
      4 => 
      array (
        'icon' => 'megaphone',
        'title' => 'Meta Ads',
        'description' => 'Run and measure ads, and capture every lead.',
        'bullets' => 
        array (
          0 => 'Launch Facebook & Instagram campaigns',
          1 => 'Ads dashboard with spend and results',
          2 => 'Lead-ad sync straight into the CRM',
        ),
      ),
      5 => 
      array (
        'icon' => 'sparkles',
        'title' => 'AI assistant',
        'description' => 'Let AI write and answer for you.',
        'bullets' => 
        array (
          0 => 'AI agents that answer from your knowledge base',
          1 => 'Generate message templates and ad copy',
          2 => 'AI nodes inside chatbot journeys',
        ),
      ),
      6 => 
      array (
        'icon' => 'code',
        'title' => 'Developer API',
        'description' => 'Plug messaging into your own software.',
        'bullets' => 
        array (
          0 => 'REST API with API keys',
          1 => 'Webhooks for delivery and inbound events',
          2 => 'Server IP binding for security',
        ),
      ),
      7 => 
      array (
        'icon' => 'building',
        'title' => 'Teams, agents & resellers',
        'description' => 'Run one business or many.',
        'bullets' => 
        array (
          0 => 'Team users with roles and permissions',
          1 => 'Agent accounts that manage their own clients',
          2 => 'Plans, add-ons, invoices and online payments',
        ),
      ),
    ),
  ),
  'faq' => 
  array (
    'title' => 'Frequently asked questions',
    'items' => 
    array (
      0 => 
      array (
        'question' => 'Do I need the official WhatsApp Business API?',
        'answer' => 'No. You can connect a number by scanning a QR code, or use the official Meta Cloud API if you prefer — both are supported.',
      ),
      1 => 
      array (
        'question' => 'Can I use more than one WhatsApp number?',
        'answer' => 'Yes. Your plan includes one number and you can add more as add-ons.',
      ),
      2 => 
      array (
        'question' => 'Do I need to know how to code to build a chatbot?',
        'answer' => 'No. The Journey Builder is drag-and-drop. Developers can still use the REST API and webhooks.',
      ),
      3 => 
      array (
        'question' => 'Can I manage Facebook and Instagram too?',
        'answer' => 'Yes. Connect your Pages and Instagram accounts to publish posts, reply to messages and comments, and run ads.',
      ),
      4 => 
      array (
        'question' => 'I run an agency. Can I manage my clients?',
        'answer' => 'Yes. Agent accounts can create and manage their own client accounts from one login.',
      ),
      5 => 
      array (
        'question' => 'How do I pay?',
        'answer' => 'Choose a plan after signing up and pay online, or request an invoice and pay by bank transfer, UPI or cash.',
      ),
    ),
  ),
);

    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable("site_contents")) {
            return;
        }

        foreach (self::OLD_DEFAULTS as $key => $old) {
            $row = DB::table("site_contents")->where("key", $key)->first();
            if ($row && json_decode((string) $row->value, true) == $old) {
                DB::table("site_contents")->where("key", $key)->delete();
            }
        }

        Cache::forget(\App\Http\Controllers\Api\PublicSiteController::CONTENT_CACHE_KEY);
    }

    public function down(): void
    {
        // Nothing to restore: the old defaults are still what an unsaved section showed.
    }
};