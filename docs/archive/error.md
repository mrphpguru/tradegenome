after login it takes to this page http://127.0.0.1:8000/admin/dashboard

# Illuminate\Database\QueryException - Internal Server Error

SQLSTATE[42S02]: Base table or view not found: 1146 Table 'tradegenome.workflow_events' doesn't exist (Connection: mysql, Host: 127.0.0.1, Port: 3306, Database: tradegenome, SQL: select * from `workflow_events` where `user_id` = 3 and `happened_at` >= 2026-05-13 08:06:31 and `happened_at` < 2026-05-20 08:06:31 order by `happened_at` asc, `id` asc)

PHP 8.3.30
Laravel 12.58.0
127.0.0.1:8000

## Stack Trace

<!--[if BLOCK]><![endif]-->0 - vendor\laravel\framework\src\Illuminate\Database\Connection.php:838
1 - vendor\laravel\framework\src\Illuminate\Database\Connection.php:794
2 - vendor\laravel\framework\src\Illuminate\Database\Connection.php:411
3 - vendor\laravel\framework\src\Illuminate\Database\Query\Builder.php:3505
4 - vendor\laravel\framework\src\Illuminate\Database\Query\Builder.php:3490
5 - vendor\laravel\framework\src\Illuminate\Database\Query\Builder.php:4080
6 - vendor\laravel\framework\src\Illuminate\Database\Query\Builder.php:3489
7 - vendor\laravel\framework\src\Illuminate\Database\Eloquent\Builder.php:902
8 - vendor\laravel\framework\src\Illuminate\Database\Eloquent\Builder.php:884
9 - app\Domain\Analytics\Queries\WorkflowEventsInPeriod.php:38
10 - app\Domain\Analytics\Reports\WorkflowFrictionReport.php:41
11 - app\Domain\Analytics\Services\AnalyticsService.php:66
12 - app\Domain\Insights\Builders\ReflectionRhythmBuilder.php:33
13 - app\Domain\Insights\Services\InsightService.php:108
14 - app\Livewire\Insights\WorkflowReflectionInsights.php:27
15 - vendor\laravel\framework\src\Illuminate\Container\BoundMethod.php:36
16 - vendor\laravel\framework\src\Illuminate\Container\Util.php:43
17 - vendor\laravel\framework\src\Illuminate\Container\BoundMethod.php:96
18 - vendor\laravel\framework\src\Illuminate\Container\BoundMethod.php:35
19 - vendor\livewire\livewire\src\Wrapped.php:23
20 - vendor\livewire\livewire\src\Mechanisms\HandleComponents\HandleComponents.php:312
21 - vendor\livewire\livewire\src\Mechanisms\HandleComponents\HandleComponents.php:272
22 - vendor\livewire\livewire\src\Mechanisms\HandleComponents\HandleComponents.php:54
23 - vendor\livewire\livewire\src\LivewireManager.php:73
24 - vendor\livewire\volt\src\LivewireManager.php:23
25 - resources\views\livewire\workspace\trader-workspace.blade.php:63
26 - vendor\livewire\livewire\src\Mechanisms\ExtendBlade\ExtendedCompilerEngine.php:37
27 - vendor\livewire\livewire\src\Mechanisms\ExtendBlade\ExtendedCompilerEngine.php:38
28 - vendor\laravel\framework\src\Illuminate\View\Engines\CompilerEngine.php:76
29 - vendor\livewire\livewire\src\Mechanisms\ExtendBlade\ExtendedCompilerEngine.php:16
30 - vendor\laravel\framework\src\Illuminate\View\View.php:208
31 - vendor\laravel\framework\src\Illuminate\View\View.php:191
32 - vendor\laravel\framework\src\Illuminate\View\View.php:160
33 - vendor\livewire\livewire\src\Mechanisms\HandleComponents\HandleComponents.php:282
34 - vendor\livewire\livewire\src\Mechanisms\HandleComponents\HandleComponents.php:326
35 - vendor\livewire\livewire\src\Mechanisms\HandleComponents\HandleComponents.php:274
36 - vendor\livewire\livewire\src\Mechanisms\HandleComponents\HandleComponents.php:54
37 - vendor\livewire\livewire\src\LivewireManager.php:73
38 - vendor\livewire\volt\src\LivewireManager.php:23
39 - resources\views\dashboard.blade.php:2
40 - vendor\laravel\framework\src\Illuminate\Filesystem\Filesystem.php:123
41 - vendor\laravel\framework\src\Illuminate\Filesystem\Filesystem.php:124
42 - vendor\laravel\framework\src\Illuminate\View\Engines\PhpEngine.php:57
43 - vendor\livewire\livewire\src\Mechanisms\ExtendBlade\ExtendedCompilerEngine.php:22
44 - vendor\laravel\framework\src\Illuminate\View\Engines\CompilerEngine.php:76
45 - vendor\livewire\livewire\src\Mechanisms\ExtendBlade\ExtendedCompilerEngine.php:10
46 - vendor\laravel\framework\src\Illuminate\View\View.php:208
47 - vendor\laravel\framework\src\Illuminate\View\View.php:191
48 - vendor\laravel\framework\src\Illuminate\View\View.php:160
49 - vendor\laravel\framework\src\Illuminate\Http\Response.php:78
50 - vendor\laravel\framework\src\Illuminate\Http\Response.php:34
51 - vendor\laravel\framework\src\Illuminate\Routing\ResponseFactory.php:61
52 - vendor\laravel\framework\src\Illuminate\Routing\ResponseFactory.php:91
53 - vendor\laravel\framework\src\Illuminate\Routing\ViewController.php:40
54 - vendor\laravel\framework\src\Illuminate\Routing\ViewController.php:57
55 - vendor\laravel\framework\src\Illuminate\Routing\ControllerDispatcher.php:43
56 - vendor\laravel\framework\src\Illuminate\Routing\Route.php:265
57 - vendor\laravel\framework\src\Illuminate\Routing\Route.php:211
58 - vendor\laravel\framework\src\Illuminate\Routing\Router.php:822
59 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:180
60 - vendor\laravel\framework\src\Illuminate\Auth\Middleware\EnsureEmailIsVerified.php:41
61 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
62 - vendor\laravel\framework\src\Illuminate\Routing\Middleware\SubstituteBindings.php:50
63 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
64 - vendor\laravel\framework\src\Illuminate\Auth\Middleware\Authenticate.php:63
65 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
66 - vendor\laravel\framework\src\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken.php:87
67 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
68 - vendor\laravel\framework\src\Illuminate\View\Middleware\ShareErrorsFromSession.php:48
69 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
70 - vendor\laravel\framework\src\Illuminate\Session\Middleware\StartSession.php:120
71 - vendor\laravel\framework\src\Illuminate\Session\Middleware\StartSession.php:63
72 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
73 - vendor\laravel\framework\src\Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse.php:36
74 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
75 - vendor\laravel\framework\src\Illuminate\Cookie\Middleware\EncryptCookies.php:74
76 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
77 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:137
78 - vendor\laravel\framework\src\Illuminate\Routing\Router.php:821
79 - vendor\laravel\framework\src\Illuminate\Routing\Router.php:800
80 - vendor\laravel\framework\src\Illuminate\Routing\Router.php:764
81 - vendor\laravel\framework\src\Illuminate\Routing\Router.php:753
82 - vendor\laravel\framework\src\Illuminate\Foundation\Http\Kernel.php:200
83 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:180
84 - vendor\livewire\livewire\src\Features\SupportDisablingBackButtonCache\DisableBackButtonCacheMiddleware.php:19
85 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
86 - vendor\laravel\framework\src\Illuminate\Foundation\Http\Middleware\TransformsRequest.php:21
87 - vendor\laravel\framework\src\Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull.php:31
88 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
89 - vendor\laravel\framework\src\Illuminate\Foundation\Http\Middleware\TransformsRequest.php:21
90 - vendor\laravel\framework\src\Illuminate\Foundation\Http\Middleware\TrimStrings.php:51
91 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
92 - vendor\laravel\framework\src\Illuminate\Http\Middleware\ValidatePostSize.php:27
93 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
94 - vendor\laravel\framework\src\Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance.php:109
95 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
96 - vendor\laravel\framework\src\Illuminate\Http\Middleware\HandleCors.php:61
97 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
98 - vendor\laravel\framework\src\Illuminate\Http\Middleware\TrustProxies.php:58
99 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
100 - vendor\laravel\framework\src\Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks.php:22
101 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
102 - vendor\laravel\framework\src\Illuminate\Http\Middleware\ValidatePathEncoding.php:26
103 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:219
104 - vendor\laravel\framework\src\Illuminate\Pipeline\Pipeline.php:137
105 - vendor\laravel\framework\src\Illuminate\Foundation\Http\Kernel.php:175
106 - vendor\laravel\framework\src\Illuminate\Foundation\Http\Kernel.php:144
107 - vendor\laravel\framework\src\Illuminate\Foundation\Application.php:1220
108 - public\index.php:20
109 - vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php:23
<!--[if ENDBLOCK]><![endif]-->
## Request

GET /admin/dashboard

## Headers

<!--[if BLOCK]><![endif]-->* **host**: 127.0.0.1:8000
* **connection**: keep-alive
* **sec-ch-ua**: "Chromium";v="148", "Google Chrome";v="148", "Not/A)Brand";v="99"
* **sec-ch-ua-mobile**: ?0
* **sec-ch-ua-platform**: "Windows"
* **dnt**: 1
* **upgrade-insecure-requests**: 1
* **user-agent**: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/148.0.0.0 Safari/537.36
* **accept**: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7
* **sec-fetch-site**: same-origin
* **sec-fetch-mode**: navigate
* **sec-fetch-user**: ?1
* **sec-fetch-dest**: document
* **referer**: http://127.0.0.1:8000/login
* **accept-encoding**: gzip, deflate, br, zstd
* **accept-language**: en-US,en;q=0.9
* **cookie**: XSRF-TOKEN=eyJpdiI6InlvTGJieGtqdG5VM21pSklLVitXU3c9PSIsInZhbHVlIjoiZzZ4R01IeW1IR2F1Nmp1WWZ6NDdPMUFtNCszbXBETXFCOUpad2dpV2RIU0E0UzdvZ2NFa0M5enhVQzRUUkVrUy9BcmFGZmUvR0RTMDl0dVBSNS9tYysyQmVRaERRRjhhNG5jckpMV0QyTmJFOVBRQkEvZG1DbUtXK0xFcHhzYkciLCJtYWMiOiJiMmQ1NTZjN2Y1MTdkN2U3ZTgyNTI5ZmI2NzQ1ZmMzODFmMjZhZDY4ZjViMGM1MGE1OWFhNjc2ZDJlZmU2MDNlIiwidGFnIjoiIn0%3D; tradegenome-session=eyJpdiI6Ikk1SU9zdzB2aS81N0lkTmg1a3hpalE9PSIsInZhbHVlIjoiNUo3SFNwZlRMYlJXREpBQ1prOVRUWHNoZWRBa29uV1ZhdlhWVTFzRmhKcnpVZGdiakJDNjNXMXRGOHA0ZGtLS1ZOU3dseXhic0NsY2JOaThyeS90bFFNMG5XTEpjbFFsQVE0TytLWnd1emU5Y3hkUldwT1l5Z1F5ck1mR3BRM3giLCJtYWMiOiI0MTQ5NDU4NmE5ZDhiMGQ2ZDZjMGE1NWEyMDM4ZGZjMDIwNDJlMDJmOWQ5MWQzODViYmQ0ZjEyNmViN2JjMzc5IiwidGFnIjoiIn0%3D
<!--[if ENDBLOCK]><![endif]-->
## Route Context

<!--[if BLOCK]><![endif]-->controller: \Illuminate\Routing\ViewController
route name: dashboard
middleware: web, auth, verified
<!--[if ENDBLOCK]><![endif]-->
## Route Parameters

<!--[if BLOCK]><![endif]-->{
    "view": "dashboard",
    "data": [],
    "status": 200,
    "headers": []
}
<!--[if ENDBLOCK]><![endif]-->
## Database Queries

<!--[if BLOCK]><![endif]-->* mysql - select * from `sessions` where `id` = 'cQL752bTVeqmpGyMXwhdOkxnfc282iNNctWz52eE' limit 1 (19.22 ms)
* mysql - select * from `users` where `id` = 3 limit 1 (0.73 ms)
* mysql - select count(*) as aggregate from `strategy_executions` where `user_id` = 3 and `status` = 'open' (0.83 ms)
* mysql - select count(*) as aggregate from `strategy_executions` where `user_id` = 3 and `status` = 'planned' (0.45 ms)
* mysql - select count(*) as aggregate from `strategy_executions` left join `execution_reviews` on `execution_reviews`.`strategy_execution_id` = `strategy_executions`.`id` where `strategy_executions`.`user_id` = 3 and `strategy_executions`.`status` = 'closed' and (`execution_reviews`.`id` is null or `execution_reviews`.`current_version_id` is null) (0.77 ms)
* mysql - select `lesson_learned` from `execution_review_versions` where exists (select * from `execution_reviews` where `execution_review_versions`.`execution_review_id` = `execution_reviews`.`id` and `user_id` = 3) and `lesson_learned` is not null and `lesson_learned` <> '' order by `submitted_at` desc limit 1 (1.47 ms)
* mysql - select * from `strategy_executions` where `user_id` = 3 and `status` = 'open' order by `opened_at` desc limit 6 (0.75 ms)
* mysql - select * from `strategy_versions` where `strategy_versions`.`id` in (7) (0.6 ms)
* mysql - select * from `strategies` where `strategies`.`id` in (6) (0.49 ms)
* mysql - select * from `trade_legs` where `trade_legs`.`strategy_execution_id` in (12, 23) order by `executed_at` asc (0.71 ms)
* mysql - select * from `strategy_executions` where `user_id` = 3 and `status` = 'planned' order by `planned_at` desc limit 6 (0.72 ms)
* mysql - select `strategy_executions`.* from `strategy_executions` left join `execution_reviews` on `execution_reviews`.`strategy_execution_id` = `strategy_executions`.`id` where `strategy_executions`.`user_id` = 3 and `strategy_executions`.`status` = 'closed' and (`execution_reviews`.`id` is null or `execution_reviews`.`current_version_id` is null) order by `strategy_executions`.`closed_at` desc limit 6 (0.97 ms)
* mysql - select * from `strategy_versions` where `strategy_versions`.`id` in (7, 11) (0.44 ms)
* mysql - select * from `strategies` where `strategies`.`id` in (6, 10) (0.41 ms)
* mysql - select * from `execution_reviews` where `execution_reviews`.`strategy_execution_id` in (19, 20, 21, 22, 24, 25) (0.8 ms)
* mysql - select * from `execution_review_versions` where exists (select * from `execution_reviews` where `execution_review_versions`.`execution_review_id` = `execution_reviews`.`id` and `user_id` = 3) and `lesson_learned` is not null and `lesson_learned` <> '' order by `submitted_at` desc limit 5 (0.81 ms)
* mysql - select * from `users` where `users`.`id` = 3 limit 1 (0.67 ms)
<!--[if ENDBLOCK]><![endif]-->