<?php
namespace Tests\Feature;

use App\Enums\ShopRole;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SidebarNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_sidebar_groups_and_icons_are_in_requested_order(): void
    {
        $owner=User::factory()->create(['role'=>ShopRole::Owner]);
        $response=$this->actingAs($owner)->get('/admin')->assertOk();
        $this->assertSidebar($response->getContent(),[
            ''=>['Dashboard'],
            'Sales & Cash'=>['Record Sale','Record Expense','Till Register','Daily Cash Close'],
            'Products & Stock'=>['Products','Opening Stock','Receive Stock','Physical Stock Count'],
            'Suppliers & Purchases'=>['Supplier Purchases','Supplier Payments & Balances'],
            'Reports & Review'=>['Daily Summary','PDF Reports','Correct Posting','Record Adjustment','Activity History'],
            'Settings'=>['Shop Settings','Staff Accounts','Exchange Rates'],
        ]);
    }

    public function test_shopkeeper_only_has_authorized_sidebar_items_and_no_empty_groups(): void
    {
        $staff=User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        $response=$this->actingAs($staff)->get('/admin')->assertOk();
        $this->assertSidebar($response->getContent(),[
            ''=>['Dashboard'],
            'Sales & Cash'=>['Record Sale','Record Expense','Till Register','Daily Cash Close'],
            'Products & Stock'=>['Products','Receive Stock','Physical Stock Count'],
        ]);
        $this->get('/admin/supplier-balances')->assertForbidden();
        $this->get('/admin/period-reports')->assertForbidden();
        $this->get('/admin/exchange-rates')->assertForbidden();
    }

    private function assertSidebar(string $html,array $expected): void
    {
        $dom=HTMLDocument::createFromString($html,LIBXML_NOERROR);
        $actual=[];
        $routes=[];
        foreach ($dom->querySelectorAll('.fi-sidebar-nav-groups > .fi-sidebar-group') as $group) {
            $name=trim($group->querySelector('.fi-sidebar-group-label')?->textContent ?? '');
            $actual[$name]=[];
            if ($name!=='') {
                $toggle=$group->querySelector('button.fi-sidebar-group-collapse-btn');
                $this->assertNotNull($toggle,"Missing collapse control for $name");
                $this->assertSame($group->querySelector('.fi-sidebar-group-items')->getAttribute('id'),$toggle->getAttribute('aria-controls'));
            }
            foreach ($group->querySelectorAll('.fi-sidebar-item-btn') as $link) {
                $label=trim($link->querySelector('.fi-sidebar-item-label')->textContent);
                $this->assertNotNull($link->querySelector('svg'),"Missing icon for $label");
                $actual[$name][]=$label;
                $routes[]=$link->getAttribute('href');
            }
        }
        $this->assertSame($expected,$actual);
        $this->assertSame(count($routes),count(array_unique($routes)));
        $this->assertStringEndsWith('/admin',$routes[0]);
    }
}
