<?php

namespace App\Controller;

use App\IsbnLab\ApiError;
use ISBNLab\Api\AuthorsApi;
use ISBNLab\Api\BooksApi;
use ISBNLab\Api\IsbnApi;
use ISBNLab\ApiException;
use ISBNLab\Model\BookBatchRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class BookController extends AbstractController
{
    public function __construct(
        private readonly BooksApi $books,
        private readonly IsbnApi $isbn,
        private readonly AuthorsApi $authors,
    ) {
    }

    /** The search form. Submitting it goes to the book page for that ISBN. */
    #[Route('/', name: 'home', methods: ['GET'])]
    public function home(Request $request): Response
    {
        $isbn = preg_replace('/[^0-9Xx]/', '', (string) $request->query->get('isbn', ''));
        if ('' !== $isbn) {
            return $this->redirectToRoute('book', ['isbn' => $isbn]);
        }

        return $this->render('book/home.html.twig');
    }

    /** One book: Free plan. */
    #[Route('/book/{isbn}', name: 'book', methods: ['GET'])]
    public function book(string $isbn): Response
    {
        try {
            $book = $this->books->getBookByIsbn($isbn);
        } catch (ApiException $e) {
            return $this->error(ApiError::from($e), $isbn);
        }

        return $this->render('book/show.html.twig', ['book' => $book]);
    }

    /**
     * Several books in one request: Standard plan and above (up to 25 ISBNs, 100 on
     * Pro, 500 on Business). Each ISBN counts as one call.
     */
    #[Route('/books', name: 'books', methods: ['GET'])]
    public function books(Request $request): Response
    {
        $text = (string) $request->query->get('isbns', '');
        $asked = array_values(array_unique(preg_split('/[\s,;]+/', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: []));
        if ([] === $asked) {
            return $this->render('book/books.html.twig', ['text' => $text]);
        }

        try {
            $found = $this->books->getBooksByIsbns(new BookBatchRequest(['isbns' => $asked]));
        } catch (ApiException $e) {
            $error = ApiError::from($e, explainBadRequest: true);

            return $this->render('book/books.html.twig', ['text' => $text, 'error' => $error], new Response(status: $error->status));
        }

        // An ISBN the catalog lacks is left out of the response, so the books are
        // matched to what was asked by ISBN (either form), not by position.
        $key = static fn (?string $isbn): string => strtoupper((string) preg_replace('/[^0-9Xx]/', '', (string) $isbn));
        $foundIsbns = [];
        foreach ($found as $book) {
            $foundIsbns[$key($book->getIsbn13())] = true;
            $foundIsbns[$key($book->getIsbn10())] = true;
        }
        $missing = array_values(array_filter($asked, static fn (string $isbn): bool => !isset($foundIsbns[$key($isbn)])));

        return $this->render('book/books.html.twig', ['text' => $text, 'books' => $found, 'asked' => $asked, 'missing' => $missing]);
    }

    /** ISBN-10, ISBN-13, EAN and ASIN for any valid ISBN: Free plan. */
    #[Route('/isbn/{isbn}', name: 'isbn', methods: ['GET'])]
    public function isbn(string $isbn): Response
    {
        try {
            $details = $this->isbn->parseIsbn($isbn);
        } catch (ApiException $e) {
            return $this->error(ApiError::from($e), $isbn);
        }

        return $this->render('book/isbn.html.twig', ['details' => $details]);
    }

    /** An author, by the id a book response gives: Standard or Pro plan. */
    #[Route('/author/{id}', name: 'author', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function author(string $id): Response
    {
        try {
            $author = $this->authors->getAuthor($id);
        } catch (ApiException $e) {
            return $this->error(ApiError::from($e));
        }

        return $this->render('book/author.html.twig', ['author' => $author]);
    }

    private function error(ApiError $error, ?string $isbn = null): Response
    {
        return $this->render('book/error.html.twig', ['error' => $error, 'isbn' => $isbn], new Response(status: $error->status));
    }
}
