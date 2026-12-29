# Customer Landing Page Project

This project is a customer landing page with a pop-up login feature and an admin section. It is built using PHP, MySQL, and Bootstrap for responsive design. The project includes a simple design with an orange logo.

## Project Structure

```
customer-landing-page
├── .agent
├── public
│   ├── index.php
│   ├── login.php
│   ├── css
│   │   └── style.css
│   ├── js
│   │   └── login-popup.js
│   └── .htaccess
├── admin
│   ├── index.php
│   ├── dashboard.php
│   ├── css
│   │   └── admin-style.css
│   └── includes
│       └── auth.php
├── includes
│   ├── config.php
│   ├── db.php
│   ├── header.php
│   ├── footer.php
│   └── functions.php
├── templates
│   ├── landing.php
│   ├── login-modal.php
│   └── admin
│       ├── layout.php
│       └── sidebar.php
├── sql
│   └── schema.sql
├── composer.json
└── README.md
```

## Installation

1. Clone the repository to your local machine.
2. Navigate to the project directory.
3. Set up a MySQL database and import the `sql/schema.sql` file to create the necessary tables.
4. Update the `includes/config.php` file with your database connection details.
5. Start the XAMPP server and navigate to `http://localhost/customer-landing-page/public/index.php` to view the landing page.

## Features

- **Customer Landing Page**: A visually appealing landing page for customers.
- **Pop-up Login**: A modal login form that allows users to authenticate without leaving the landing page.
- **Admin Section**: A simple admin dashboard for managing the application.
- **Responsive Design**: Built with Bootstrap to ensure compatibility across devices.

## Usage

- Access the landing page to view the content and use the login feature.
- Admin users can log in to access the admin dashboard for managing the application.

## License

This project is open-source and available for modification and distribution under the MIT License.