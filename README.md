# university-student-marketplace

To run:
Before the first run, prepare the backend database and seed the roles and marketplace categories:
Set-Location backend
php artisan migrate --seed

Start the backend from the project root:
Set-Location backend
php artisan serve --host=127.0.0.1 --port=8000

In a second terminal, start the frontend from the project root:
Set-Location frontend
npm run dev