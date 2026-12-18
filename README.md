# SecureBank

SecureBank is a web-based banking management application developed
with Symfony. It allows customers to manage their bank accounts,
request financial operations and apply for loans.

Administrators manage customers, approve financial operations
and supervise banking activities.

## 1. Technologies

| Technology | Usage |
|---|---|
| PHP 8.2+ | Backend |
| Symfony 7.4 | Application framework |
| Twig | Frontend templates |
| Doctrine ORM | Database management |
| MySQL / MariaDB | Relational database |
| HTML, CSS, JavaScript | User interface |
| Symfony Security | Authentication and authorization |
| Composer | Dependency management |

## 2. Project Architecture

SecureBank follows the Model-View-Controller (MVC) architecture
within a single Symfony application.

```mermaid
flowchart TD
    U[Customer / Administrator]
    V[Twig Templates]
    S[Symfony Security]
    C[Controllers]
    B[Business Services]
    R[Doctrine Repositories]
    E[Entities]
    D[(Database)]

    U -->|Request| S
    S --> C
    C --> B
    C --> R
    C --> E
    B --> E
    R --> D
    E -->|Doctrine ORM| D
    C --> V
    V -->|Response| U
```

### Main components

| Component | Responsibility |
|---|---|
| Controllers | Handle HTTP requests and application operations |
| Entities | Represent business data |
| Repositories | Retrieve data from the database |
| Services | Implement loan and scoring rules |
| Templates | Display the user interface |
| Security | Manage authentication and access permissions |
| Forms | Handle registration and validation |
| Enums | Define statuses and operation types |

### Project structure

- `src/Controller/` — Application controllers
- `src/Entity/` — Database entities
- `src/Repository/` — Database queries
- `src/Service/` — Business rules
- `src/Security/` — Authentication and user verification
- `src/Form/` — Symfony forms
- `src/Enum/` — Application enumerations
- `templates/` — Twig templates
- `assets/` — CSS and JavaScript
- `config/` — Application configuration
- `migrations/` — Database migrations

## 3. Entity-Association Diagram

The application contains five main entities.

```mermaid
erDiagram
    USER o|--o| CUSTOMER : has
    CUSTOMER ||--o{ ACCOUNT : owns
    ACCOUNT ||--o{ TRANSACTION : source
    ACCOUNT ||--o{ TRANSACTION : destination
    ACCOUNT o|--o{ LOAN : receives
    USER o|--o{ TRANSACTION : decides
    USER o|--o{ LOAN : decides

    USER {
        int id PK
        string email UK
        string password
        json roles
        string status
        datetime decided_at
    }

    CUSTOMER {
        int id PK
        string first_name
        string last_name
        string phone
        string address
        date birth_date
        int user_id FK
    }

    ACCOUNT {
        int id PK
        string iban UK
        string type
        decimal balance
        string status
        int score
        datetime score_updated_at
        int customer_id FK
    }

    TRANSACTION {
        int id PK
        decimal amount
        string type
        string status
        string label
        datetime created_at
        datetime decided_at
        int source_account_id FK
        int destination_account_id FK
        int decided_by_id FK
    }

    LOAN {
        int id PK
        decimal amount
        decimal interest_rate
        int duration_months
        int score_at_request
        string status
        datetime requested_at
        datetime decided_at
        int account_id FK
        int decided_by_id FK
    }
```

### Entity descriptions

| Entity | Description |
|---|---|
| User | Authentication credentials, roles and user status |
| Customer | Customer personal information |
| Account | Bank account, balance, IBAN and credit score |
| Transaction | Deposit, withdrawal or transfer |
| Loan | Loan request, interest rate and repayment duration |

A customer can own multiple bank accounts.
Each account can participate in multiple transactions and loans.
Administrators are represented by users with the ROLE_ADMIN role.

## 4. Main Functionalities

### Customer

- Register and log in.
- View and update personal information.
- View account balances.
- Create banking accounts.
- Change account types.
- Request account closure.
- Request deposits.
- Request withdrawals.
- Transfer money between accounts.
- View transaction history.
- Check loan eligibility.
- Request loans.
- Follow loan and transaction statuses.

### Administrator

- Approve or reject registrations.
- Block and reactivate users.
- Manage and delete customer profiles.
- Activate, freeze and close bank accounts.
- Manage account scores.
- Approve or reject transactions.
- Approve or reject loan requests.
- Mark loans as paid off.
- View operation history.

## 5. Account Types

- Checking Account
- Savings Account
- Business Account

## 6. Banking Workflow

### Customer registration

```mermaid
flowchart TD
    A[Customer registration] --> B[Pending user and account]
    B --> C[Administrator review]
    C --> D{Approved?}
    D -->|Yes| E[Activate user and account]
    E --> F[Customer login]
    D -->|No| G[Registration rejected]
```

### Financial transaction

```mermaid
flowchart TD
    A[Customer requests transaction]
    A --> B[Validate request]
    B --> C{Valid?}
    C -->|No| D[Display error]
    C -->|Yes| E[Pending transaction]
    E --> F[Administrator review]
    F --> G{Approved?}
    G -->|Yes| H[Execute transaction]
    H --> I[Update balance and eligible score]
    G -->|No| J[Reject transaction]
```

Deposits, withdrawals and transfers require administrator
approval before execution.

## 7. Loan and Scoring System

SecureBank uses two business services.

- `LoanPolicy` determines loan eligibility, maximum amount
  and interest rate.
- `ScorePolicy` awards score points for eligible completed
  transactions.

### Loan eligibility

| Account score | Maximum loan | Interest rate |
|---|---:|---:|
| Below 400 | Not eligible | — |
| 400–599 | 5,000 | 12% |
| 600–799 | 20,000 | 9% |
| 800–1000 | 50,000 | 6% |

Additional conditions apply.

- The account must be active.
- The account cannot have another pending or active loan.
- Loan duration must be between 6 and 60 months.
- The maximum account score is 1000.

## 8. Security

SecureBank implements several application security mechanisms.

| Mechanism | Implementation |
|---|---|
| Authentication | Symfony Security and custom authenticator |
| Authorization | Role-based access control |
| Password protection | Symfony PasswordHasher |
| XSS protection | Twig automatic escaping |
| SQL Injection protection | Doctrine ORM and parameterized queries |
| CSRF protection | Tokens on login, registration and banking forms |
| Input validation | Symfony constraints and controller validation |
| Account verification | Administrator approval and user status checks |

## 9. Installation

### Requirements

- PHP 8.2 or higher
- Composer
- MySQL or MariaDB
- PHP PDO MySQL extension
- Symfony CLI

### Clone the repository

```bash
git clone https://github.com/chaher-bah/SecureBank.git
cd SecureBank
```

### Install dependencies

```bash
composer install
```

### Configure the database

Create a `.env.local` file and configure the database connection.

```dotenv
DATABASE_URL="mysql://username:password@127.0.0.1:3306/securebank?charset=utf8mb4"
```

Replace the username and password with your local credentials.
Configure a private APP_SECRET for your environment.

The existing migration uses MySQL-compatible SQL. The supplied
Docker Compose configuration uses PostgreSQL and requires
alignment before it can be used with that migration.

### Create the database

```bash
php bin/console doctrine:database:create
php bin/console doctrine:migrations:migrate
```

### Start the application

```bash
symfony server:start
```

Open the URL displayed by Symfony CLI.

### Application routes

| Route | Description |
|---|---|
| `/login` | Authentication |
| `/register` | Customer registration |
| `/dashboard` | Customer dashboard |
| `/admin` | Administrator dashboard |
| `/logout` | Logout |

An administrator account with ROLE_ADMIN must be provisioned
to approve new customer registrations.

## 10. Project Purpose

SecureBank is an educational banking application demonstrating
MVC architecture, database management, authentication,
authorization, web security and financial business rules.
