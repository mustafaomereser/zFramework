# Benchmark: zFramework 3.6.0

> **Measured on 1 January 2027**, with the versions of that day: zFramework 3.6.0, php-application-server 1.4.0, PHP 8.6,
> Laravel 13, Laravel Go 0.1.1, Laravel Rust 0.1.0. All of them go on changing, and newer versions will give other numbers.

The same small application, written once for each framework, on the same machine with the same database. It was run by the
author of zFramework, so read it with that in mind; the places where it loses are in here too.

**In short, on four cores:** zFramework on [php-application-server](https://github.com/mustafaomereser/php-application-server)
answers 7,497 requests/s, Laravel Octane 674. Under PHP-FPM it is 4,916 against 575. Laravel Rust (6,896) and Laravel Go
(5,381) are behind, Beego (7,675) is level. On one core Beego and Laravel Rust are ahead.

## Requests per second

Mixed reads: half of them a list of 50 records, the rest a paginated list and single records. Application, nginx and MySQL
share the cores and the memory in the heading.

| Mixed reads | ½ core, 512 MB | 1 core, 1 GB | 2 cores, 2 GB | 4 cores, 8 GB | 8 cores, 16 GB | 12 cores, 24 GB |
|---|---:|---:|---:|---:|---:|---:|
| Plain PHP (FPM) | 1,369 | 2,865 | 5,536 | 11,121 | 18,026 | 21,148 |
| Beego (Go) | 1,167 | 2,633 | 4,327 | 7,675 | 12,743 | 15,402 |
| **zFramework, app server** | 914 | 1,972 | 3,961 | 7,497 | 12,552 | 16,033 |
| Laravel Rust 0.1.0 | 1,071 | 2,331 | 3,945 | 6,896 | 11,081 | 13,332 |
| Laravel Go 0.1.1 | 779 | 1,733 | 2,980 | 5,381 | 8,814 | 10,631 |
| **zFramework, FPM** | 638 | 1,325 | 2,579 | 4,916 | 8,083 | 10,334 |
| Laravel 13, Octane | 85 | 182 | 351 | 674 | 1,062 | 1,305 |
| Laravel 13, FPM | 71 | 150 | 304 | 575 | 882 | 1,081 |

By kind of request:

| 4 cores | Empty page | One record | List of 50 | Mixed reads | Insert |
|---|---:|---:|---:|---:|---:|
| Plain PHP (FPM) | 61,471 | 16,353 | 10,523 | 11,121 | 4,497 |
| Beego (Go) | 100,843 | 18,884 | 7,080 | 7,675 | 7,124 |
| **zFramework, app server** | 53,306 | 11,097 | 7,134 | 7,497 | 3,979 |
| Laravel Rust 0.1.0 | 70,200 | 12,161 | 6,361 | 6,896 | 6,062 |
| Laravel Go 0.1.1 | 62,184 | 10,745 | 5,027 | 5,381 | 3,839 |
| **zFramework, FPM** | 14,238 | 6,445 | 4,773 | 4,916 | 3,279 |
| Laravel 13, Octane | 6,089 | 2,522 | 572 | 674 | 1,090 |
| Laravel 13, FPM | 2,905 | 1,406 | 498 | 575 | 774 |

Beego reads the list with one query, the others with two. Its empty, waiting and insert pages were added for this test.

## What a request costs

From five minutes without a break. None of them returned an error.

| 4 cores, mixed reads | CPU per request, application | MySQL | nginx | Slowest 1 % | Memory |
|---|---:|---:|---:|---:|---:|
| Plain PHP (FPM) | 143 µs | 138 µs | 85 µs | 8 ms | 25 MB |
| Beego (Go) | 262 µs | 143 µs | 71 µs | 27 ms | 20 MB |
| **zFramework, app server** | 276 µs | 162 µs | 94 µs | 11 ms | 54 MB |
| Laravel Rust 0.1.0 | 328 µs | 144 µs | 72 µs | 18 ms | 20 MB |
| Laravel Go 0.1.1 | 412 µs | 180 µs | 84 µs | 27 ms | 20 MB |
| **zFramework, FPM** | 515 µs | 181 µs | 115 µs | 16 ms | 31 MB |
| Laravel 13, Octane | 5,471 µs | 256 µs | 140 µs | 112 ms | 138 MB |
| Laravel 13, FPM | 6,366 µs | 308 µs | 158 µs | 128 ms | 35 MB |

## Many connections

Mixed reads, four cores, `net.core.somaxconn` at 16,384. At the default of 4,096, FPM and the application server answer 502
at 5,000 connections; the installer of the application server raises the limit.

| Open connections | 100 | 1,000 | 5,000 | 10,000 | Errors at 10,000 |
|---|---:|---:|---:|---:|---:|
| Plain PHP (FPM) | 10,778 | 10,956 | 10,644 | 10,805 | 0 |
| Beego (Go) | 7,894 | 8,596 | 8,045 | 7,627 | 970 |
| **zFramework, app server** | 7,445 | 7,707 | 7,637 | 7,599 | 0 |
| Laravel Rust 0.1.0 | 6,161 | 5,129 | 4,744 | 4,502 | 0 |
| Laravel Go 0.1.1 | 5,670 | 5,824 | 5,055 | 4,946 | 0 |
| **zFramework, FPM** | 4,803 | 4,870 | 4,906 | 4,869 | 0 |
| Laravel 13, Octane | 682 | 657 | 659 | 634 | 0 |
| Laravel 13, FPM | 586 | 588 | 577 | 575 | 0 |

## Pages that wait for another service

| 1,000 visitors, 100 ms wait in every request | requests/s | Slowest 1 % | Memory |
|---|---:|---:|---:|
| Beego (Go) | 9,667 | 141 ms | 60 MB |
| Laravel Go 0.1.1 | 9,522 | 170 ms | 107 MB |
| Laravel Rust 0.1.0 | 8,185 | 1,163 ms | 78 MB |
| Plain PHP (FPM) | 2,528 | 406 ms | 218 MB |
| **zFramework, FPM** | 2,496 | 414 ms | 285 MB |
| **zFramework, app server** | 2,487 | 504 ms | 365 MB |
| Laravel 13, FPM | 2,455 | 422 ms | 419 MB |
| Laravel 13, Octane | 617 | 1,655 ms | 381 MB |

Go and Rust are far ahead here: in PHP a request that waits holds a worker. The PHP entries ran with 256 workers, Octane with
64. With the shipped `max-workers` of 32 zFramework answers about 320/s; raise it for an application that waits a lot.

## Trying to break the application server

Twelve minutes with signed-in visitors, transactions, uploads, slow clients and queue jobs, while this was done to it:

| Done | Times |
|---|---:|
| Three workers killed at once | 252 |
| Code reloaded | 175 |
| A whole group of workers killed | 61 |
| Database stopped and started | 42 |
| Main process killed | 35 |
| A page that runs out of memory | 1,440 |
| An upload cut short | 5,450 |

| Result | |
|---|---:|
| Visitors who saw somebody else's data | 0 |
| Damaged files, of 17,627 uploads | 0 |
| Queue jobs that ran twice at the same time | 0 |
| Successful requests during the run | 332,000 |
| Successful requests afterwards, of 300 | 300 |

Then 15 minutes of steady load: 8 million requests, no worker died, and the memory of eight workers stayed at 32 MB.

## Where it loses

- **Small servers:** on one core Beego is 34 % faster and Laravel Rust 18 %.
- **Reading one record:** on four cores Beego 18,884, Laravel Rust 12,161, zFramework 11,097.
- **Inserts:** Beego 7,124, Laravel Rust 6,062, zFramework 3,979.
- **An empty page:** Beego 100,843, Laravel Rust 70,200, zFramework 53,306.
- **Pages that wait for another service:** Go and Rust answer 3 to 4 times as many.
- **Memory:** 45 MB on the application server (54 MB after five minutes) and 30 MB under FPM, against about 18 MB for Go and Rust.
- **The application server is new.** It has been through hard tests, not through months on a real site. It needs Linux and a
  server of your own; on Windows and shared hosting FPM or Apache stays.

In a real application slow queries take most of the time, and the differences above shrink.

## How it was measured

- Intel i7-13650HX laptop, Ubuntu in WSL2 on Windows. Other machines give other numbers; the proportions are the point.
- The load generator ran on eight cores of its own.
- The number of workers was searched for each framework and each size, and each ran with its best.
- Speed: three rounds, the median. The five-minute runs, the connections, the waiting pages and the breaking test: once.
- PHP 8.6 with opcache. JIT is on under the application server only, its default, and is worth about 8 % there; under FPM it
  made no difference.
- The connection, waiting and breaking tests ran before the last two fixes of 3.6.0, the speed tests on the final code.
- Not tested: more than 12 cores, HTTP/2, TLS, and in this round PostgreSQL and MongoDB.

Found a mistake in it? [Open an issue](https://github.com/mustafaomereser/zFramework/issues).
